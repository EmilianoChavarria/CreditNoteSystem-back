<?php

namespace App\Services;

use App\Models\Customer;
use App\Services\BanxicoService;
use App\Models\Request as RequestModel;
use App\Models\RequestClassification;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRequestCurrentStep;
use App\Models\WorkflowRequestHistory;
use App\Models\WorkflowRequestStep;
use App\Models\WorkflowStep;
use App\Models\Role;
use App\Models\ReturnOrder;
use App\Models\ReturnOrderRequest;
use App\Models\WorkflowStepTransition;
use App\Mail\RequestPendingApprovalMail;
use App\Mail\PendingApprovalReminderMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RequestWorkflowService
{
    private const AMOUNT_FIELDS = [
        'totalAmount',
        'amount',
        'replenishmentAmount',
        'replenishmentTotal',
        'warehouseAmount',
        'warehouseTotal',
    ];

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly BanxicoService $banxicoService,
        private readonly EmailSenderService $emailSender,
    ) {
    }

    public function assignRequestToWorkflow(RequestModel $requestModel, int $actionUserId, bool $stayAtInitialStep = false): void
    {
        $classification = RequestClassification::find($requestModel->classificationId);

        if (!$classification) {
            throw ValidationException::withMessages([
                'classificationId' => ['No existe la clasificacion seleccionada.'],
            ]);
        }

        $isTypeLinkedToClassification = $classification->requestTypes()
            ->where('id', $requestModel->requestTypeId)
            ->exists();

        if (!$isTypeLinkedToClassification) {
            throw ValidationException::withMessages([
                'classificationId' => ['La clasificacion no pertenece al tipo de solicitud indicado.'],
            ]);
        }

        $workflow = Workflow::query()
            ->where('requestTypeId', $requestModel->requestTypeId)
            ->where('classificationType', $classification->type)
            ->where('isActive', true)
            ->orderBy('id')
            ->first();

        if (!$workflow) {
            throw ValidationException::withMessages([
                'workflow' => ['No existe un workflow activo para el tipo de solicitud y la clasificacion.type.'],
            ]);
        }

        $initialStep = WorkflowStep::query()
            ->where('workflowId', $workflow->id)
            ->where('isInitialStep', true)
            ->orderBy('stepOrder')
            ->first();

        if (!$initialStep) {
            throw ValidationException::withMessages([
                'workflowStep' => ['El workflow seleccionado no tiene paso inicial configurado.'],
            ]);
        }

        $firstOperationalStep = $this->resolveFirstOperationalStep($workflow, (int) $initialStep->id);

        if (!$firstOperationalStep || (int) $firstOperationalStep->id === (int) $initialStep->id || $stayAtInitialStep) {
            $assignedUserId = $this->resolveAssignedUserIdForStep($requestModel, $initialStep);

            $requestStep = WorkflowRequestStep::create([
                'requestId' => $requestModel->id,
                'workflowStepId' => $initialStep->id,
                'assignedRoleId' => $initialStep->roleId,
                'assignedUserId' => $assignedUserId,
                'status' => 'pending',
                'startedAt' => now(),
            ]);

            WorkflowRequestCurrentStep::updateOrCreate(
                ['requestId' => $requestModel->id],
                [
                    'workflowId' => $workflow->id,
                    'workflowStepId' => $initialStep->id,
                    'assignedRoleId' => $initialStep->roleId,
                    'assignedUserId' => $assignedUserId,
                    'status' => 'pending',
                ]
            );

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $requestStep->id,
                'requestId' => $requestModel->id,
                'workflowStepId' => $initialStep->id,
                'actionUserId' => $actionUserId,
                'actionType' => 'created',
                'comments' => 'Solicitud creada y asignada al flujo inicial.',
            ]);

            return;
        }

        $initialRequestStep = WorkflowRequestStep::create([
            'requestId' => $requestModel->id,
            'workflowStepId' => $initialStep->id,
            'assignedRoleId' => $initialStep->roleId,
            'assignedUserId' => $actionUserId,
            'status' => 'approved',
            'startedAt' => now(),
            'completedAt' => now(),
        ]);

        WorkflowRequestHistory::create([
            'requestWorkflowStepId' => $initialRequestStep->id,
            'requestId' => $requestModel->id,
            'workflowStepId' => $initialStep->id,
            'actionUserId' => $actionUserId,
            'actionType' => 'created',
            'comments' => 'Solicitud creada. El paso inicial se registró solo como referencia visual.',
        ]);

        $firstOperationalAssignedUserId = $this->resolveAssignedUserIdForStep($requestModel, $firstOperationalStep);

        $firstOperationalRequestStep = WorkflowRequestStep::create([
            'requestId' => $requestModel->id,
            'workflowStepId' => $firstOperationalStep->id,
            'assignedRoleId' => $firstOperationalStep->roleId,
            'assignedUserId' => $firstOperationalAssignedUserId,
            'status' => 'pending',
            'startedAt' => now(),
        ]);

        WorkflowRequestCurrentStep::updateOrCreate(
            ['requestId' => $requestModel->id],
            [
                'workflowId' => $workflow->id,
                'workflowStepId' => $firstOperationalStep->id,
                'assignedRoleId' => $firstOperationalStep->roleId,
                'assignedUserId' => $firstOperationalAssignedUserId,
                'status' => 'pending',
            ]
        );

        WorkflowRequestHistory::create([
            'requestWorkflowStepId' => $firstOperationalRequestStep->id,
            'requestId' => $requestModel->id,
            'workflowStepId' => $firstOperationalStep->id,
            'actionUserId' => $actionUserId,
            'actionType' => 'routed',
            'comments' => 'Solicitud iniciada en el primer paso operativo del flujo.',
        ]);
    }

    public function notifyAssignedUser(int $requestId): void
    {
        $currentStep = WorkflowRequestCurrentStep::query()
            ->with('assignedRole')
            ->where('requestId', $requestId)
            ->where('status', 'pending')
            ->first();

        if (!$currentStep) {
            return;
        }

        $requestModel = RequestModel::query()
            ->with(['requestType', 'classification'])
            ->find($requestId);

        if (!$requestModel) {
            return;
        }

        $creatorId = (int) ($requestModel->userId ?? 0);
        $creatorEmail = null;
        if ($creatorId > 0) {
            $creator = User::query()
                ->where('id', $creatorId)
                ->where('isActive', true)
                ->whereNull('deletedAt')
                ->first();
            if ($creator && !empty($creator->email)) {
                $creatorEmail = $creator->email;
            }
        }

        $roleName = mb_strtoupper((string) ($currentStep->assignedRole?->roleName ?? ''));
        $isBroadcastRole = in_array($roleName, ['REPLENISHMENT', 'WAREHOUSE', 'IT'], true)
            || str_contains($roleName, 'CS LEADER');

        Log::info('[notifyAssignedUser] paso actual', [
            'requestId'       => $requestId,
            'roleName'        => $roleName,
            'isBroadcastRole' => $isBroadcastRole,
            'assignedRoleId'  => $currentStep->assignedRoleId,
            'assignedUserId'  => $currentStep->assignedUserId,
        ]);

        if ($isBroadcastRole && $currentStep->assignedRoleId) {
            $users = User::query()
                ->where('roleId', (int) $currentStep->assignedRoleId)
                ->where('isActive', true)
                ->whereNull('deletedAt')
                ->get();

            Log::info('[notifyAssignedUser] usuarios encontrados para rol broadcast', [
                'requestId' => $requestId,
                'roleName'  => $roleName,
                'roleId'    => $currentStep->assignedRoleId,
                'count'     => $users->count(),
                'userIds'   => $users->pluck('id')->all(),
            ]);

            foreach ($users as $user) {
                $this->notificationService->createAssignedRequestNotification($requestModel, (int) $user->id);

                if (empty($user->email)) {
                    Log::warning('[notifyAssignedUser] usuario sin email, correo omitido', [
                        'requestId' => $requestId,
                        'userId'    => $user->id,
                        'roleName'  => $roleName,
                    ]);
                    continue;
                }

                $ccEmail = ($creatorId > 0 && $creatorId !== (int) $user->id) ? $creatorEmail : null;

                $mail = new RequestPendingApprovalMail(
                    fullName: $user->fullName,
                    requestNumber: (string) $requestModel->requestNumber,
                    requestType: (string) ($requestModel->requestType?->name ?? ''),
                    classification: (string) ($requestModel->classification?->name ?? ''),
                    locale: (string) ($user->preferredLanguage ?? 'es'),
                );

                $this->emailSender->send($mail, $user->email, $ccEmail);
            }

            return;
        }

        if ($currentStep->assignedUserId === null) {
            Log::info('[notifyAssignedUser] sin assignedUserId, no se envia correo', ['requestId' => $requestId]);
            return;
        }

        $this->notificationService->createAssignedRequestNotification($requestModel, (int) $currentStep->assignedUserId);

        $assignedUser = User::query()
            ->where('id', $currentStep->assignedUserId)
            ->where('isActive', true)
            ->whereNull('deletedAt')
            ->first();

        if (!$assignedUser || empty($assignedUser->email)) {
            Log::warning('[notifyAssignedUser] usuario asignado no disponible o sin email, correo omitido', [
                'requestId'      => $requestId,
                'assignedUserId' => $currentStep->assignedUserId,
                'found'          => (bool) $assignedUser,
            ]);
            return;
        }

        $ccEmail = ($creatorId > 0 && $creatorId !== (int) $currentStep->assignedUserId) ? $creatorEmail : null;

        $mail = new RequestPendingApprovalMail(
            fullName: $assignedUser->fullName,
            requestNumber: (string) $requestModel->requestNumber,
            requestType: (string) ($requestModel->requestType?->name ?? ''),
            classification: (string) ($requestModel->classification?->name ?? ''),
            locale: (string) ($assignedUser->preferredLanguage ?? 'es'),
        );

        $this->emailSender->send($mail, $assignedUser->email, $ccEmail);
    }

    /**
     * Crea la notificación in-app resumida y envía el correo con la tabla de solicitudes
     * pendientes a cada usuario afectado por una acción masiva (aprobación, rechazo o regreso).
     *
     * @param array<int, array<int, array{requestNumber: string, requestType: string, classification: string}>> $requestDetailsByUser
     * @param string $action uno de 'approve', 'reject', 'sendBack' — controla el asunto del correo
     */
    private function notifyMassAssignedUsers(array $requestDetailsByUser, string $action = 'approve'): void
    {
        foreach ($requestDetailsByUser as $userId => $requests) {
            $requestNumbers = array_column($requests, 'requestNumber');
            $this->notificationService->createAssignedRequestsSummaryNotification((int) $userId, $requestNumbers);

            $user = User::query()
                ->where('id', $userId)
                ->where('isActive', true)
                ->whereNull('deletedAt')
                ->first();

            if (!$user || empty($user->email)) {
                continue;
            }

            $this->emailSender->send(
                new PendingApprovalReminderMail(
                    fullName: (string) $user->fullName,
                    requests: $requests,
                    locale: (string) ($user->preferredLanguage ?? 'es'),
                    action: $action,
                ),
                (string) $user->email
            );
        }
    }

    public function approve(int $requestId, mixed $authUser, bool $isAdmin, ?string $comments): array
    {
        return DB::transaction(function () use ($requestId, $authUser, $isAdmin, $comments) {
            $requestModel = RequestModel::query()->lockForUpdate()->find($requestId);

            if (!$requestModel) {
                return ['ok' => false, 'status' => 404, 'payload' => ['message' => 'Request no encontrada']];
            }

            if ($requestModel->status === 'cancelled') {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No se puede aprobar una solicitud cancelada']];
            }

            if (!$requestModel->attachments()->exists()) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'La solicitud ' . $requestModel->requestNumber . ' no tiene archivos adjuntos. No se puede aprobar.']];
            }

            $currentStep = WorkflowRequestCurrentStep::query()->where('requestId', $requestId)->lockForUpdate()->first();
            if (!$currentStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'La solicitud no tiene un paso actual asignado']];
            }

            $isAssignedUser = $currentStep->assignedUserId !== null && (int) $currentStep->assignedUserId === (int) $authUser->id;
            $isRoleAssigned = (int) $currentStep->assignedRoleId === (int) $authUser->roleId
                && Role::query()
                    ->where('id', (int) $currentStep->assignedRoleId)
                    ->where(function ($roleQuery) {
                        $roleQuery->whereIn('roleName', ['REPLENISHMENT', 'WAREHOUSE', 'IT'])
                            ->orWhereRaw('UPPER(roleName) LIKE ?', ['%CS LEADER%']);
                    })
                    ->exists();

            if (!$isAdmin && !$isAssignedUser && !$isRoleAssigned) {
                return ['ok' => false, 'status' => 403, 'payload' => ['message' => 'No tienes permisos para aprobar esta solicitud en el paso actual (asignación por usuario)']];
            }

            $activeRequestStep = WorkflowRequestStep::query()
                ->where('requestId', $requestId)
                ->where('workflowStepId', $currentStep->workflowStepId)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (!$activeRequestStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No existe un paso pendiente para aprobar']];
            }

            $currentWorkflowStep = WorkflowStep::query()->find($currentStep->workflowStepId);
            if (!$currentWorkflowStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'El paso actual del workflow no existe']];
            }

            $resolved = $this->resolveNextStep($requestModel, $currentWorkflowStep);
            $nextStep = $resolved ? $resolved['step'] : null;
            $transitionMarkAsApproved = $resolved ? $resolved['markAsApproved'] : false;
            $isFinalStep = !$nextStep || (bool) $currentWorkflowStep->isFinalStep;

            if (!$isFinalStep) {
                $nextAssignedUserId = $this->resolveAssignedUserIdForStep($requestModel, $nextStep);
                if ($nextAssignedUserId === null) {
                    $nextRoleName = mb_strtoupper((string) optional($nextStep->role)->roleName);
                    $message = str_contains($nextRoleName, 'CS LEADER')
                        ? 'No se puede avanzar la solicitud porque el solicitante no tiene un CS Leader asignado.'
                        : 'No se encontró un usuario disponible para el siguiente paso del flujo "' . $nextStep->stepName . '". No se puede avanzar la solicitud.';

                    return ['ok' => false, 'status' => 422, 'payload' => ['message' => $message]];
                }
            }

            // Auditor credits/debits (tipos 3 y 4): para liberar en el paso final
            // son obligatorios el número de orden y el número de crédito.
            if ($isFinalStep && in_array((int) $requestModel->requestTypeId, [3, 4], true)) {
                $missing = [];
                if (trim((string) $requestModel->orderNumber) === '') {
                    $missing[] = 'número de orden SAP';
                }
                if (trim((string) $requestModel->creditNumber) === '') {
                    $missing[] = 'número de nota de crédito';
                }

                if (!empty($missing)) {
                    return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'La solicitud ' . $requestModel->requestNumber . ' no se puede liberar: falta capturar ' . implode(' y ', $missing) . '.']];
                }
            }

            $activeRequestStep->update(['status' => 'approved', 'completedAt' => now()]);

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $activeRequestStep->id,
                'requestId' => $requestId,
                'workflowStepId' => $currentWorkflowStep->id,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'approved',
                'comments' => $comments,
            ]);

            if ($isFinalStep) {
                $currentStep->update(['status' => 'approved']);
                $requestModel->update(['status' => 'released']);

                ReturnOrder::whereIn('id', ReturnOrderRequest::where('requestId', $requestModel->id)->pluck('returnOrderId'))
                    ->update(['status' => 'released']);

                return [
                    'ok' => true,
                    'status' => 200,
                    'payload' => [
                        'message' => 'Solicitud aprobada y flujo finalizado',
                        'data' => $requestModel->refresh(),
                    ],
                    'notifyUserId' => null,
                ];
            }

            $nextRequestStep = WorkflowRequestStep::create([
                'requestId' => $requestId,
                'workflowStepId' => $nextStep->id,
                'assignedRoleId' => $nextStep->roleId,
                'assignedUserId' => $nextAssignedUserId,
                'status' => 'pending',
                'startedAt' => now(),
            ]);

            WorkflowRequestCurrentStep::updateOrCreate(
                ['requestId' => $requestId],
                [
                    'workflowId' => $currentStep->workflowId,
                    'workflowStepId' => $nextStep->id,
                    'assignedRoleId' => $nextStep->roleId,
                    'assignedUserId' => $nextAssignedUserId,
                    'status' => 'pending',
                ]
            );

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $nextRequestStep->id,
                'requestId' => $requestId,
                'workflowStepId' => $nextStep->id,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'routed',
                'comments' => 'Solicitud enviada al siguiente paso del flujo.',
            ]);

            $newStatus = ($transitionMarkAsApproved || $requestModel->status === 'approved') ? 'approved' : 'pending';
            $requestModel->update(['status' => $newStatus]);

            return [
                'ok' => true,
                'status' => 200,
                'payload' => [
                    'message' => 'Solicitud aprobada y enviada al siguiente paso',
                    'data' => $requestModel->refresh(),
                ],
                'notifyUserId' => $nextAssignedUserId,
            ];
        });
    }

    public function reject(int $requestId, mixed $authUser, bool $isAdmin, string $comments): array
    {
        return DB::transaction(function () use ($requestId, $authUser, $isAdmin, $comments) {
            $requestModel = RequestModel::query()->lockForUpdate()->find($requestId);
            if (!$requestModel) {
                return ['ok' => false, 'status' => 404, 'payload' => ['message' => 'Request no encontrada']];
            }

            if ($requestModel->status === 'cancelled') {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No se puede rechazar una solicitud cancelada']];
            }

            $currentStep = WorkflowRequestCurrentStep::query()->where('requestId', $requestId)->lockForUpdate()->first();
            if (!$currentStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'La solicitud no tiene un paso actual asignado']];
            }

            $isAssignedUser = $currentStep->assignedUserId !== null && (int) $currentStep->assignedUserId === (int) $authUser->id;
            $isRoleAssigned = (int) $currentStep->assignedRoleId === (int) $authUser->roleId
                && Role::query()
                    ->where('id', (int) $currentStep->assignedRoleId)
                    ->where(function ($roleQuery) {
                        $roleQuery->whereIn('roleName', ['REPLENISHMENT', 'WAREHOUSE', 'IT'])
                            ->orWhereRaw('UPPER(roleName) LIKE ?', ['%CS LEADER%']);
                    })
                    ->exists();

            if (!$isAdmin && !$isAssignedUser && !$isRoleAssigned) {
                return ['ok' => false, 'status' => 403, 'payload' => ['message' => 'No tienes permisos para rechazar esta solicitud en el paso actual (asignación por usuario)']];
            }

            $activeRequestStep = WorkflowRequestStep::query()
                ->where('requestId', $requestId)
                ->where('workflowStepId', $currentStep->workflowStepId)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (!$activeRequestStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No existe un paso pendiente para rechazar']];
            }

            $currentWorkflowStep = WorkflowStep::query()->find($currentStep->workflowStepId);
            if (!$currentWorkflowStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'El paso actual del workflow no existe']];
            }

            if ((bool) $currentWorkflowStep->isInitialStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No se puede rechazar una solicitud que se encuentra en el paso inicial del flujo']];
            }

            $activeRequestStep->update(['status' => 'rejected', 'completedAt' => now()]);

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $activeRequestStep->id,
                'requestId' => $requestId,
                'workflowStepId' => $currentStep->workflowStepId,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'rejected',
                'comments' => $comments,
            ]);

            $previousStep = $this->resolvePreviousStepByOrder($currentWorkflowStep);
            if (!$previousStep) {
                $currentStep->update(['status' => 'rejected']);
                $requestModel->update(['status' => 'rejected']);

                return [
                    'ok' => true,
                    'status' => 200,
                    'payload' => [
                        'message' => 'Solicitud rechazada. No existe paso anterior para regresar',
                        'data' => $requestModel->refresh(),
                    ],
                    'notifyUserId' => null,
                ];
            }

            $previousAssignedUserId = $this->resolveAssignedUserIdForStep($requestModel, $previousStep);
            $previousRequestStep = WorkflowRequestStep::create([
                'requestId' => $requestId,
                'workflowStepId' => $previousStep->id,
                'assignedRoleId' => $previousStep->roleId,
                'assignedUserId' => $previousAssignedUserId,
                'status' => 'pending',
                'startedAt' => now(),
            ]);

            WorkflowRequestCurrentStep::updateOrCreate(
                ['requestId' => $requestId],
                [
                    'workflowId' => $currentStep->workflowId,
                    'workflowStepId' => $previousStep->id,
                    'assignedRoleId' => $previousStep->roleId,
                    'assignedUserId' => $previousAssignedUserId,
                    'status' => 'pending',
                ]
            );

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $previousRequestStep->id,
                'requestId' => $requestId,
                'workflowStepId' => $previousStep->id,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'routed_back',
                'comments' => 'Solicitud regresada al paso anterior del flujo.',
            ]);

            if ($requestModel->status !== 'approved') {
                $requestModel->update(['status' => 'pending']);
            }

            return [
                'ok' => true,
                'status' => 200,
                'payload' => [
                    'message' => 'Solicitud rechazada y regresada al paso anterior',
                    'data' => $requestModel->refresh(),
                ],
                'notifyUserId' => $previousAssignedUserId,
            ];
        });
    }

    public function cancel(int $requestId, mixed $authUser, bool $isAdmin, ?string $comments): array
    {
        return DB::transaction(function () use ($requestId, $authUser, $isAdmin, $comments) {
            $requestModel = RequestModel::query()->lockForUpdate()->find($requestId);

            if (!$requestModel) {
                return ['ok' => false, 'status' => 404, 'payload' => ['message' => 'Request no encontrada']];
            }

            $nonCancellableStatuses = ['released', 'cancelled', 'draft'];
            if (in_array($requestModel->status, $nonCancellableStatuses, true)) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No se puede cancelar una solicitud con estatus "' . $requestModel->status . '"']];
            }

            if (!$isAdmin && (int) $requestModel->userId !== (int) $authUser->id) {
                return ['ok' => false, 'status' => 403, 'payload' => ['message' => 'No tienes permisos para cancelar esta solicitud']];
            }

            $currentStep = WorkflowRequestCurrentStep::query()
                ->where('requestId', $requestId)
                ->lockForUpdate()
                ->first();

            $activeRequestStep = WorkflowRequestStep::query()
                ->where('requestId', $requestId)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $stepForHistory = $activeRequestStep ?? WorkflowRequestStep::query()
                ->where('requestId', $requestId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($activeRequestStep) {
                $activeRequestStep->update(['status' => 'cancelled', 'completedAt' => now()]);
            }

            if ($stepForHistory) {
                WorkflowRequestHistory::create([
                    'requestWorkflowStepId' => $stepForHistory->id,
                    'requestId' => $requestId,
                    'workflowStepId' => $stepForHistory->workflowStepId,
                    'actionUserId' => (int) $authUser->id,
                    'actionType' => 'cancelled',
                    'comments' => $comments,
                ]);
            }

            if ($currentStep) {
                $currentStep->update(['status' => 'cancelled']);
            }

            $requestModel->update(['status' => 'cancelled']);

            ReturnOrder::whereIn('id', ReturnOrderRequest::where('requestId', $requestModel->id)->pluck('returnOrderId'))
                ->update(['status' => 'cancelled']);

            return [
                'ok' => true,
                'status' => 200,
                'payload' => [
                    'message' => 'Solicitud cancelada correctamente',
                    'data' => $requestModel->refresh(),
                ],
            ];
        });
    }

    public function sendBack(int $requestId, int $targetWorkflowStepId, mixed $authUser, bool $isAdmin, string $comments): array
    {
        return DB::transaction(function () use ($requestId, $targetWorkflowStepId, $authUser, $isAdmin, $comments) {
            $requestModel = RequestModel::query()->lockForUpdate()->find($requestId);

            if (!$requestModel) {
                return ['ok' => false, 'status' => 404, 'payload' => ['message' => 'Request no encontrada']];
            }

            if (in_array($requestModel->status, ['released', 'rejected', 'cancelled', 'draft'], true)) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'No se puede regresar una solicitud con estatus "' . $requestModel->status . '"']];
            }

            $currentStep = WorkflowRequestCurrentStep::query()
                ->where('requestId', $requestId)
                ->lockForUpdate()
                ->first();

            if (!$currentStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'La solicitud no tiene un paso actual asignado']];
            }

            if (!$isAdmin && ($currentStep->assignedUserId === null || (int) $currentStep->assignedUserId !== (int) $authUser->id)) {
                return ['ok' => false, 'status' => 403, 'payload' => ['message' => 'No tienes permisos para regresar esta solicitud en el paso actual']];
            }

            $currentWorkflowStep = WorkflowStep::query()->find($currentStep->workflowStepId);

            if (!$currentWorkflowStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'El paso actual del workflow no existe']];
            }

            $targetWorkflowStep = WorkflowStep::query()
                ->where('id', $targetWorkflowStepId)
                ->where('workflowId', $currentWorkflowStep->workflowId)
                ->where('stepOrder', '<', $currentWorkflowStep->stepOrder)
                ->first();

            if (!$targetWorkflowStep) {
                return ['ok' => false, 'status' => 422, 'payload' => ['message' => 'El paso destino no es válido. Debe ser un paso anterior del mismo flujo de trabajo']];
            }

            $activeRequestStep = WorkflowRequestStep::query()
                ->where('requestId', $requestId)
                ->where('workflowStepId', $currentStep->workflowStepId)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($activeRequestStep) {
                $activeRequestStep->update(['status' => 'sent_back', 'completedAt' => now()]);
            }

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $activeRequestStep?->id ?? WorkflowRequestStep::query()
                    ->where('requestId', $requestId)
                    ->orderByDesc('id')
                    ->value('id'),
                'requestId' => $requestId,
                'workflowStepId' => $currentWorkflowStep->id,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'sent_back',
                'comments' => $comments,
            ]);

            $targetAssignedUserId = $this->resolveAssignedUserIdForStep($requestModel, $targetWorkflowStep);

            $targetRequestStep = WorkflowRequestStep::create([
                'requestId' => $requestId,
                'workflowStepId' => $targetWorkflowStep->id,
                'assignedRoleId' => $targetWorkflowStep->roleId,
                'assignedUserId' => $targetAssignedUserId,
                'status' => 'pending',
                'startedAt' => now(),
            ]);

            WorkflowRequestCurrentStep::updateOrCreate(
                ['requestId' => $requestId],
                [
                    'workflowId' => $currentStep->workflowId,
                    'workflowStepId' => $targetWorkflowStep->id,
                    'assignedRoleId' => $targetWorkflowStep->roleId,
                    'assignedUserId' => $targetAssignedUserId,
                    'status' => 'pending',
                ]
            );

            WorkflowRequestHistory::create([
                'requestWorkflowStepId' => $targetRequestStep->id,
                'requestId' => $requestId,
                'workflowStepId' => $targetWorkflowStep->id,
                'actionUserId' => (int) $authUser->id,
                'actionType' => 'routed_back',
                'comments' => 'Solicitud regresada al paso: ' . $targetWorkflowStep->stepName,
            ]);

            if ($requestModel->status !== 'approved') {
                $requestModel->update(['status' => 'pending']);
            }

            return [
                'ok' => true,
                'status' => 200,
                'payload' => [
                    'message' => 'Solicitud regresada al paso: ' . $targetWorkflowStep->stepName,
                    'data' => $requestModel->refresh(),
                ],
                'notifyUserId' => $targetAssignedUserId,
            ];
        });
    }

    public function approveMass(array $requestIds, mixed $authUser, bool $isAdmin, ?string $comments): array
    {
        set_time_limit(300);

        $approvedIds = [];
        $failed = [];
        $requestDetailsByUser = [];
        Log::error('Array de solicitudes', [
            'id´s' => $requestIds,
        ]);
        foreach ($requestIds as $requestId) {
            $requestModel = RequestModel::query()->with(['requestType', 'classification'])->find($requestId);
            $requestNumber = (string) ($requestModel->requestNumber ?? $requestId);

            try {
                $result = $this->approve((int) $requestId, $authUser, $isAdmin, $comments);
            } catch (\Throwable $e) {
                \Log::error("[approveMass] Error inesperado en solicitud {$requestId}: " . $e->getMessage());
                $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => 'Error inesperado: ' . $e->getMessage()];
                continue;
            }

            if ($result['ok']) {
                $approvedIds[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber];

                $notifyUserId = $result['notifyUserId'] ?? null;
                if (!empty($notifyUserId)) {
                    $requestDetailsByUser[(int) $notifyUserId][] = [
                        'requestNumber' => $requestNumber,
                        'requestType' => (string) ($requestModel->requestType?->name ?? ''),
                        'classification' => (string) ($requestModel->classification?->name ?? ''),
                    ];
                }

                continue;
            }

            $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => (string) ($result['payload']['message'] ?? 'Error')];
        }

        $this->notifyMassAssignedUsers($requestDetailsByUser, 'approve');

        return [
            'totalReceived' => count($requestIds),
            'totalApproved' => count($approvedIds),
            'totalFailed' => count($failed),
            'approvedRequestIds' => $approvedIds,
            'failedRequests' => $failed,
        ];
    }

    public function rejectMass(array $requestIds, mixed $authUser, bool $isAdmin, string $comments): array
    {
        set_time_limit(300);

        $rejectedIds = [];
        $failed = [];
        $requestDetailsByUser = [];

        foreach ($requestIds as $requestId) {
            $requestModel = RequestModel::query()->with(['requestType', 'classification'])->find($requestId);
            $requestNumber = (string) ($requestModel->requestNumber ?? $requestId);

            try {
                $result = $this->reject((int) $requestId, $authUser, $isAdmin, $comments);
            } catch (\Throwable $e) {
                \Log::error("[rejectMass] Error inesperado en solicitud {$requestId}: " . $e->getMessage());
                $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => 'Error inesperado: ' . $e->getMessage()];
                continue;
            }

            if ($result['ok']) {
                $rejectedIds[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber];

                $notifyUserId = $result['notifyUserId'] ?? null;
                if (!empty($notifyUserId)) {
                    $requestDetailsByUser[(int) $notifyUserId][] = [
                        'requestNumber' => $requestNumber,
                        'requestType' => (string) ($requestModel->requestType?->name ?? ''),
                        'classification' => (string) ($requestModel->classification?->name ?? ''),
                    ];
                }

                continue;
            }

            $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => (string) ($result['payload']['message'] ?? 'Error')];
        }

        $this->notifyMassAssignedUsers($requestDetailsByUser, 'reject');

        return [
            'totalReceived' => count($requestIds),
            'totalRejected' => count($rejectedIds),
            'totalFailed' => count($failed),
            'rejectedRequestIds' => $rejectedIds,
            'failedRequests' => $failed,
            'commentApplied' => $comments,
        ];
    }

    public function cancelMass(array $requestIds, mixed $authUser, bool $isAdmin, ?string $comments): array
    {
        set_time_limit(300);

        $cancelledIds = [];
        $failed = [];

        foreach ($requestIds as $requestId) {
            $requestNumber = (string) (RequestModel::query()->where('id', $requestId)->value('requestNumber') ?? $requestId);

            try {
                $result = $this->cancel((int) $requestId, $authUser, $isAdmin, $comments);
            } catch (\Throwable $e) {
                \Log::error("[cancelMass] Error inesperado en solicitud {$requestId}: " . $e->getMessage());
                $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => 'Error inesperado: ' . $e->getMessage()];
                continue;
            }

            if ($result['ok']) {
                $cancelledIds[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber];
                continue;
            }

            $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => (string) ($result['payload']['message'] ?? 'Error')];
        }

        return [
            'totalReceived' => count($requestIds),
            'totalCancelled' => count($cancelledIds),
            'totalFailed' => count($failed),
            'cancelledRequestIds' => $cancelledIds,
            'failedRequests' => $failed,
        ];
    }

    public function sendBackMass(array $requestIds, int $targetWorkflowStepId, mixed $authUser, bool $isAdmin, ?string $comments): array
    {
        set_time_limit(300);

        $sentBackIds = [];
        $failed = [];
        $requestDetailsByUser = [];

        foreach ($requestIds as $requestId) {
            $requestModel = RequestModel::query()->with(['requestType', 'classification'])->find($requestId);
            $requestNumber = (string) ($requestModel->requestNumber ?? $requestId);

            try {
                $result = $this->sendBack((int) $requestId, $targetWorkflowStepId, $authUser, $isAdmin, (string) ($comments ?? ''));
            } catch (\Throwable $e) {
                \Log::error("[sendBackMass] Error inesperado en solicitud {$requestId}: " . $e->getMessage());
                $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => 'Error inesperado: ' . $e->getMessage()];
                continue;
            }

            if ($result['ok']) {
                $sentBackIds[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber];

                $notifyUserId = $result['notifyUserId'] ?? null;
                if (!empty($notifyUserId)) {
                    $requestDetailsByUser[(int) $notifyUserId][] = [
                        'requestNumber' => $requestNumber,
                        'requestType' => (string) ($requestModel->requestType?->name ?? ''),
                        'classification' => (string) ($requestModel->classification?->name ?? ''),
                    ];
                }

                continue;
            }

            $failed[] = ['requestId' => (int) $requestId, 'requestNumber' => $requestNumber, 'reason' => (string) ($result['payload']['message'] ?? 'Error')];
        }

        $this->notifyMassAssignedUsers($requestDetailsByUser, 'sendBack');

        return [
            'totalReceived' => count($requestIds),
            'totalSentBack' => count($sentBackIds),
            'totalFailed' => count($failed),
            'sentBackRequestIds' => $sentBackIds,
            'failedRequests' => $failed,
        ];
    }

    /**
     * @return array{step: WorkflowStep, markAsApproved: bool}|null
     */
    private function resolveNextStep(RequestModel $requestModel, WorkflowStep $currentStep): ?array
    {
        $transitions = WorkflowStepTransition::query()
            ->where('workflowId', $currentStep->workflowId)
            ->where('fromStepId', $currentStep->id)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        if ($transitions->isEmpty()) {
            $step = $this->resolveNextStepByOrder($currentStep);
            return $step ? ['step' => $step, 'markAsApproved' => false] : null;
        }

        foreach ($transitions as $transition) {
            if ($this->matchesTransitionCondition($requestModel, $transition)) {
                $nextByTransition = WorkflowStep::query()
                    ->where('id', $transition->toStepId)
                    ->where('workflowId', $currentStep->workflowId)
                    ->first();

                if ($nextByTransition) {
                    return ['step' => $nextByTransition, 'markAsApproved' => (bool) $transition->markAsApproved];
                }
            }
        }

        $step = $this->resolveNextStepByOrder($currentStep);
        return $step ? ['step' => $step, 'markAsApproved' => false] : null;
    }

    private function resolveNextStepByOrder(WorkflowStep $currentStep): ?WorkflowStep
    {
        return WorkflowStep::query()
            ->where('workflowId', $currentStep->workflowId)
            ->where('stepOrder', '>', $currentStep->stepOrder)
            ->orderBy('stepOrder')
            ->orderBy('id')
            ->first();
    }

    private function resolvePreviousStepByOrder(WorkflowStep $currentStep): ?WorkflowStep
    {
        return WorkflowStep::query()
            ->where('workflowId', $currentStep->workflowId)
            ->where('stepOrder', '<', $currentStep->stepOrder)
            ->orderByDesc('stepOrder')
            ->orderByDesc('id')
            ->first();
    }

    private function resolveFirstOperationalStep(Workflow $workflow, int $initialStepId): ?WorkflowStep
    {
        return WorkflowStep::query()
            ->where('workflowId', $workflow->id)
            ->where('id', '!=', $initialStepId)
            ->orderBy('stepOrder')
            ->orderBy('id')
            ->first();
    }

    private function matchesTransitionCondition(RequestModel $requestModel, mixed $transition): bool
    {
        if ($transition->conditionField === null || $transition->conditionField === '') {
            return true;
        }

        $field = (string) $transition->conditionField;

        $left = data_get($requestModel, $field);
        $operator = (string) ($transition->conditionOperator ?? '==');
        $rightRaw = $transition->conditionValue;

        if (in_array($operator, ['>', '<', '>=', '<='], true)) {
            if (!is_numeric($left) || !is_numeric($rightRaw)) {
                return false;
            }

            $leftNumber = (float) $left;
            $rightNumber = (float) $rightRaw;

            // Convert amount fields to USD before comparing so condition values
            // are always expressed in USD regardless of request currency.
            if (in_array($field, self::AMOUNT_FIELDS, true)) {
                $currency = mb_strtoupper((string) ($requestModel->currency ?? ''));
                if ($currency === 'MXN') {
                    $rate = $this->banxicoService->getCurrentUsdRate();
                    if ($rate > 0) {
                        $leftNumber = $leftNumber / $rate;
                    }
                }
            }

            return match ($operator) {
                '>' => $leftNumber > $rightNumber,
                '<' => $leftNumber < $rightNumber,
                '>=' => $leftNumber >= $rightNumber,
                '<=' => $leftNumber <= $rightNumber,
                default => false,
            };
        }

        $leftString = (string) $left;
        $rightString = (string) $rightRaw;

        return match ($operator) {
            '=', '==' => $leftString === $rightString,
            '!=', '<>' => $leftString !== $rightString,
            default => false,
        };
    }

    private function resolveAssignedUserIdForStep(RequestModel $requestModel, WorkflowStep $step): ?int
    {
        $step->loadMissing('role');
        $roleName = mb_strtoupper((string) optional($step->role)->roleName);

        if (str_contains($roleName, 'REQUESTER') && str_contains($roleName, 'CS LEADER')) {
            return $this->resolveCsLeaderAssignedUserId($requestModel);
        }

        if (str_contains($roleName, 'REQUESTER')) {
            $classification = RequestClassification::find($requestModel->classificationId);
            $classificationType = mb_strtolower((string) ($classification?->type ?? ''));
            if (str_contains($classificationType, 'marketing')) {
                return $this->resolveProcessorAssignedUserId($requestModel);
            }
            $creatorId = (int) ($requestModel->userId ?? 0);
            return $creatorId > 0 ? $creatorId : null;
        }

        if (str_contains($roleName, 'CS LEADER')) {
            return $this->resolveCsLeaderAssignedUserId($requestModel);
        }

        if (str_contains($roleName, 'MANAGER') && !str_contains($roleName, 'GENERAL MANAGER')) {
            return $this->resolveManagerAssignedUserId($requestModel);
        }

        if (str_contains($roleName, 'PROCESSOR')) {
            $classification = RequestClassification::find($requestModel->classificationId);
            $classificationType = mb_strtolower((string) ($classification?->type ?? ''));
            if (str_contains($classificationType, 'marketing')) {
                return $this->resolveProcessorAssignedUserId($requestModel);
            }
        }

        return $this->resolveFirstUserByRoleId((int) $step->roleId);
    }

    private function resolveManagerAssignedUserId(RequestModel $requestModel): ?int
    {
        if ((int) $requestModel->requestTypeId === 6) {
            return 14;
        }

        $customerId = (int) ($requestModel->customerId ?? 0);
        if ($customerId <= 0) {
            return null;
        }

        $classification = RequestClassification::find($requestModel->classificationId);
        $classificationType = mb_strtolower((string) ($classification?->type ?? ''));

        $managerColumn = match (true) {
            str_contains($classificationType, 'finance') => 'financeManagerId',
            str_contains($classificationType, 'marketing') => 'marketingManagerId',
            str_contains($classificationType, 'customer') => 'salesManagerId',
            default => 'salesManagerId',
        };

        $customer = Customer::query()->where('idClient', $customerId)->first();
        $candidateUserId = $customer?->{$managerColumn} ? (int) $customer->{$managerColumn} : null;

        if ($candidateUserId !== null && $this->isActiveUser($candidateUserId)) {
            return $candidateUserId;
        }

        $extTable = 'clientes_TME700618RC7_ext';
        if (
            Schema::connection('invoices')->hasTable($extTable)
            && Schema::connection('invoices')->hasColumn($extTable, 'idCliente')
            && Schema::connection('invoices')->hasColumn($extTable, $managerColumn)
        ) {
            $candidateUserId = DB::connection('invoices')->table($extTable)
                ->where('idCliente', $customerId)
                ->value($managerColumn);

            if ($candidateUserId !== null && $this->isActiveUser((int) $candidateUserId)) {
                return (int) $candidateUserId;
            }
        }

        return null;
    }

    private function resolveProcessorAssignedUserId(RequestModel $requestModel): ?int
    {
        $customerId = (int) ($requestModel->customerId ?? 0);
        if ($customerId <= 0) {
            return null;
        }

        $extTable = 'clientes_TME700618RC7_ext';
        if (
            Schema::connection('invoices')->hasTable($extTable)
            && Schema::connection('invoices')->hasColumn($extTable, 'idCliente')
            && Schema::connection('invoices')->hasColumn($extTable, 'processorId')
        ) {
            $candidateUserId = DB::connection('invoices')->table($extTable)
                ->where('idCliente', $customerId)
                ->value('processorId');

            if ($candidateUserId !== null && $this->isActiveUser((int) $candidateUserId)) {
                return (int) $candidateUserId;
            }
        }

        return null;
    }

    private function resolveCsLeaderAssignedUserId(RequestModel $requestModel): ?int
    {
        $customerId = (int) ($requestModel->customerId ?? 0);
        if ($customerId <= 0) {
            return null;
        }

        $extTable = 'clientes_TME700618RC7_ext';
        if (
            Schema::connection('invoices')->hasTable($extTable)
            && Schema::connection('invoices')->hasColumn($extTable, 'idCliente')
            && Schema::connection('invoices')->hasColumn($extTable, 'csLeaderId')
        ) {
            $candidateUserId = DB::connection('invoices')->table($extTable)
                ->where('idCliente', $customerId)
                ->value('csLeaderId');

            if ($candidateUserId !== null && $this->isActiveUser((int) $candidateUserId)) {
                return (int) $candidateUserId;
            }
        }

        return null;
    }

    private function resolveFirstUserByRoleId(int $roleId): ?int
    {
        if ($roleId <= 0) {
            return null;
        }

        $user = User::query()
            ->where('roleId', $roleId)
            ->where('isActive', true)
            ->whereNull('deletedAt')
            ->orderBy('id')
            ->first();

        if ($user) {
            Log::info('[resolveFirstUserByRoleId] user found by primary role', ['roleId' => $roleId, 'userId' => $user->id]);
            return (int) $user->id;
        }

        $equivalentroleid = Role::query()->where('id', $roleId)->value('equivalentroleid');

        Log::info('[resolveFirstUserByRoleId] no primary user, checking equivalent', [
            'roleId' => $roleId,
            'equivalentroleid' => $equivalentroleid,
        ]);

        if ($equivalentroleid) {
            $fallbackUser = User::query()
                ->where('roleId', (int) $equivalentroleid)
                ->where('isActive', true)
                ->whereNull('deletedAt')
                ->orderBy('id')
                ->first();

            Log::info('[resolveFirstUserByRoleId] fallback result via role equivalentroleid', [
                'equivalentroleid' => $equivalentroleid,
                'fallbackUserId' => $fallbackUser?->id,
            ]);

            if ($fallbackUser) {
                return (int) $fallbackUser->id;
            }
        }

        $reverseRoleIds = Role::query()
            ->where('equivalentroleid', $roleId)
            ->pluck('id');

        Log::info('[resolveFirstUserByRoleId] checking reverse equivalent roles', [
            'roleId' => $roleId,
            'reverseRoleIds' => $reverseRoleIds,
        ]);

        if ($reverseRoleIds->isEmpty()) {
            return null;
        }

        $reverseUser = User::query()
            ->whereIn('roleId', $reverseRoleIds)
            ->where('isActive', true)
            ->whereNull('deletedAt')
            ->orderBy('id')
            ->first();

        Log::info('[resolveFirstUserByRoleId] reverse equivalent result', [
            'reverseUserId' => $reverseUser?->id,
        ]);

        return $reverseUser ? (int) $reverseUser->id : null;
    }

    private function isActiveUser(int $userId): bool
    {
        return User::query()
            ->where('id', $userId)
            ->where('isActive', true)
            ->whereNull('deletedAt')
            ->exists();
    }
}