<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LoginResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uid' => $this->uid,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'store_uid' => $this->store_uid,
            'status' => $this->status,
            'roles' => $this->roles->pluck('name'),
            'stores' => $this->whenLoaded('stores', function () {
                return $this->stores->map(fn ($s) => [
                    'uid' => $s->uid,
                    'nama' => $s->nama,
                    'is_central' => $s->is_central ?? false,
                ]);
            }),
        ];
    }
}
