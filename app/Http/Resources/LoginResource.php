<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\Store;

class LoginResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // ponytail: admin sees all active stores so the frontend switcher lists every store
        $stores = $this->whenLoaded('stores', function () {
            if ($this->hasRole('admin')) {
                return Store::where('is_active', true)->get()->map(fn ($s) => [
                    'uid' => $s->uid,
                    'nama' => $s->nama,
                    'is_central' => $s->is_central ?? false,
                ]);
            }

            return $this->stores->map(fn ($s) => [
                'uid' => $s->uid,
                'nama' => $s->nama,
                'is_central' => $s->is_central ?? false,
            ]);
        });

        return [
            'uid' => $this->uid,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'store_uid' => $this->store_uid,
            'status' => $this->status,
            'roles' => $this->roles->pluck('name'),
            'permissions' => $this->getAllPermissions()->pluck('name'),
            'stores' => $stores,
        ];
    }
}
