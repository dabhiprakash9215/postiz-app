<?php

namespace App\Auth;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;

class OrganizationApiKeys
{
    public function getOrCreate(Organization $organization): string
    {
        if ($organization->api_key_hash && $organization->api_key_ciphertext) {
            return $organization->api_key_ciphertext;
        }

        return $this->save($organization, rotate: false);
    }

    public function rotate(Organization $organization): string
    {
        return $this->save($organization, rotate: true);
    }

    private function save(Organization $organization, bool $rotate): string
    {
        return DB::transaction(function () use ($organization, $rotate): string {
            $current = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if (! $rotate && $current->api_key_hash && $current->api_key_ciphertext) {
                return $current->api_key_ciphertext;
            }

            $key = 'pza_'.bin2hex(random_bytes(32));
            $current->forceFill(['api_key_ciphertext' => $key, 'api_key_hash' => hash('sha256', $key)])->save();

            return $key;
        }, attempts: 3);
    }
}
