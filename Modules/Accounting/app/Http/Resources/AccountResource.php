<?php

namespace Modules\Accounting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'level' => $this->level,
            'parent' => AccountResource::make($this->parent),
            'balance' => $this->balance,
            'active' => $this->active,
            'accepts_payments' => $this->accepts_payments,
        ];
    }
}
