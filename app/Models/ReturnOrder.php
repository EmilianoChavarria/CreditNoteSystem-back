<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReturnOrder extends Model
{
    const CREATED_AT = 'createdAt';
    const UPDATED_AT = 'updatedAt';

    protected $table = 'returnorders';

    protected $fillable = [
        'clientId',
        'userId',
        'status',
        'notes',
        'chargeTypeId',
        'customRate',
        'discountAmount',
        'discountReason',
        'currency',
        'orderStatus',
    ];

    protected $casts = [
        'createdAt'    => 'datetime',
        'updatedAt'    => 'datetime',
        'chargeTypeId' => 'integer',
        'customRate'   => 'decimal:2',
        'discountAmount' => 'decimal:2',
        'orderStatus'  => 'boolean',
    ];

    public function items()
    {
        return $this->hasMany(ReturnOrderItem::class, 'returnOrderId');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'userId');
    }

    public function chargeType()
    {
        return $this->belongsTo(ChargeType::class, 'chargeTypeId');
    }

    public function returnOrderRequest()
    {
        return $this->hasOne(ReturnOrderRequest::class, 'returnOrderId');
    }
}
