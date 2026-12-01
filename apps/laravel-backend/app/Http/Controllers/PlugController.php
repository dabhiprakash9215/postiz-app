<?php

namespace App\Http\Controllers;

use App\Models\Plug;
use App\Models\SocialConnection;
use App\Policies\MembershipPolicy;
use App\Social\Plugs\Plugs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PlugController
{
    public function __construct(private Plugs $plugs) {}

    public function list(): JsonResponse
    {
        return response()->json(['plugs' => $this->plugs->catalog()]);
    }

    public function internalPlugs(string $provider): JsonResponse
    {
        return response()->json(['internalPlugs' => $this->plugs->internalCatalog($provider)]);
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $channel = SocialConnection::query()->where('organization_id', $organization)->findOrFail($id);
        $records = Plug::query()->where('organization_id', $organization)
            ->where('social_connection_id', $channel->id)
            ->orderBy('created_at')->get();

        return response()->json($records->map(fn (Plug $plug) => $this->present($plug))->values()->all());
    }

    public function store(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $channel = SocialConnection::query()->where('organization_id', $organization)->findOrFail($id);

        $data = $request->validate([
            'func' => ['required', 'string', 'max:64'],
            'fields' => ['present', 'array', 'max:20'],
            'fields.*.name' => ['required', 'string', 'max:64'],
            'fields.*.value' => ['present'],
        ]);

        $descriptor = $this->findDescriptor($channel->provider, $data['func']);
        if ($descriptor === null) {
            throw ValidationException::withMessages(['func' => 'This channel does not support the requested plug.']);
        }

        $submitted = [];
        foreach ($data['fields'] as $field) {
            $raw = $field['value'];
            if (! is_scalar($raw) && $raw !== null) {
                throw ValidationException::withMessages(['fields' => 'Invalid plug field value.']);
            }
            $value = (string) ($raw ?? '');
            if (mb_strlen($value, 'UTF-8') > 5000) {
                throw ValidationException::withMessages(['fields' => 'Plug field value is too long.']);
            }
            $submitted[$field['name']] = $value;
        }

        $normalized = [];
        foreach ($descriptor['fields'] as $spec) {
            $name = $spec['name'];
            $value = (string) ($submitted[$name] ?? '');
            if ($name === 'likesAmount' && preg_match('/\A\d+\z/', $value) !== 1) {
                throw ValidationException::withMessages(['fields' => 'Enter a valid number of likes.']);
            }
            if ($name === 'post' && mb_strlen($value, 'UTF-8') < 3) {
                throw ValidationException::withMessages(['fields' => 'Plug post text must be at least 3 characters.']);
            }
            $normalized[] = ['name' => $name, 'value' => $value];
        }

        $plug = Plug::query()->updateOrCreate([
            'plug_function' => $data['func'],
            'social_connection_id' => $channel->id,
        ], [
            'organization_id' => $organization,
            'data' => $normalized,
            'activated' => true,
        ]);

        return response()->json($this->present($plug));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['status' => ['required', 'boolean']]);
        $organization = $request->attributes->get('organization')->id;
        $plug = Plug::query()->where('organization_id', $organization)->findOrFail($id);
        $plug->update(['activated' => $data['status']]);

        return response()->json($this->present($plug->refresh()));
    }

    private function findDescriptor(string $provider, string $method): ?array
    {
        foreach ($this->plugs->catalog() as $entry) {
            if ($entry['identifier'] !== $provider) {
                continue;
            }
            foreach ($entry['plugs'] as $plug) {
                if ($plug['methodName'] === $method) {
                    return $plug;
                }
            }
        }

        return null;
    }

    private function present(Plug $plug): array
    {
        return [
            'id' => $plug->id,
            'plugFunction' => $plug->plug_function,
            'integrationId' => $plug->social_connection_id,
            'organizationId' => $plug->organization_id,
            'activated' => $plug->activated,
            'data' => json_encode($plug->data ?? [], JSON_THROW_ON_ERROR),
        ];
    }
}
