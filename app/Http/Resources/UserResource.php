<?php

namespace App\Http\Resources;

use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // ponytail: admin sees all active stores so the frontend switcher lists every store
        $stores = $this->whenLoaded('stores', function () {
            if ($this->hasRole('admin')) {
                return Store::where('is_active', true)->get()->map(fn ($s) => [
                    'uid' => $s->uid,
                    'nama' => $s->nama,
                    'alamat' => $s->alamat,
                    'telepon' => $s->telepon,
                    'is_active' => $s->is_active,
                    'is_central' => $s->is_central ?? false,
                ]);
            }

            return $this->stores->map(fn ($s) => [
                'uid' => $s->uid,
                'nama' => $s->nama,
                'alamat' => $s->alamat,
                'telepon' => $s->telepon,
                'is_active' => $s->is_active,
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
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
