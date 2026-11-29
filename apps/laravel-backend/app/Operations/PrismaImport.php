<?php

namespace App\Operations;

use App\Social\Mastodon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class PrismaImport
{
    private const TABLES = ['organizations', 'users', 'organization_user', 'social_connections', 'media', 'posts'];

    private array $files = [];

    public function __construct(private Mastodon $mastodon) {}

    public function run(string $snapshot, ?string $database, ?string $mediaDir, ?string $mastodonOrigin, bool $apply, callable $emit): int
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! $database || $database !== DB::connection()->getDatabaseName()) {
            $emit(['error' => 'Supply --database with the exact name of the configured MySQL destination.']);

            return 1;
        }

        $mastodonOrigin = $mastodonOrigin === null ? null : rtrim($mastodonOrigin, '/');
        if ($mastodonOrigin !== null && $mastodonOrigin !== $this->mastodon->origin()) {
            $emit(['error' => 'The verified source Mastodon origin must match the enabled destination origin.']);

            return 1;
        }

        $input = is_file($snapshot) ? @fopen($snapshot, 'rb') : false;
        if (! $input) {
            $emit(['error' => 'The private snapshot could not be opened.']);

            return 1;
        }

        $lock = hash('sha256', 'postiz:import-prisma:'.$database);
        $locked = false;
        $committed = false;
        $line = 1;
        try {
            $locked = (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired === 1;
            if (! $locked) {
                throw new RuntimeException('Another import holds the target database lock.');
            }

            DB::beginTransaction();
            foreach ([...self::TABLES, 'scheduled_publish_jobs'] as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException('The destination must be freshly migrated and empty.');
                }
            }
            if ($this->read(fgets($input)) !== ['format' => 'postiz-prisma-v1']) {
                throw new RuntimeException('Invalid snapshot header.');
            }

            $seen = $inserted = array_fill_keys(self::TABLES, 0);
            $skipped = $review = [];
            $tableIndex = 0;
            while (($raw = fgets($input)) !== false) {
                $line++;
                $event = $this->read($raw);
                if (isset($event['counts'])) {
                    $expected = $event['counts'];
                    break;
                }
                $table = $event['table'] ?? null;
                $row = $event['row'] ?? null;
                $index = array_search($table, self::TABLES, true);
                if ($index === false || $index < $tableIndex || ! is_array($row)) {
                    throw new RuntimeException('Snapshot rows are out of order or malformed.');
                }
                $tableIndex = $index;
                $seen[$table]++;
                $sourceId = $this->sourceId($row['id'] ?? null);
                $reason = $this->import($table, $row, $sourceId, $mediaDir, $mastodonOrigin, $apply);
                $targetId = $this->targetId($sourceId);
                $workflow = $table === 'posts' && $row['state'] === 'QUEUE' && $row['deletedAt'] === null
                    ? ['workflowId' => 'post_'.$sourceId, 'publishDateUtc' => $this->date($row['publishDate'])]
                    : [];
                if ($reason && ! str_starts_with($reason, 'review:')) {
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                    $emit(['table' => $table, 'sourceId' => $sourceId, 'skipped' => $reason] + $workflow);
                    continue;
                }
                $inserted[$table]++;
                if ($reason || $targetId !== $sourceId) {
                    $record = ['table' => $table, 'sourceId' => $sourceId, 'targetId' => $targetId];
                    if ($reason) {
                        $review[$reason] = ($review[$reason] ?? 0) + 1;
                        $record['review'] = substr($reason, 7);
                    }
                    $emit($record + $workflow);
                }
            }

            if (! isset($expected) || $expected !== $seen || fgets($input) !== false || ! feof($input)) {
                throw new RuntimeException('Snapshot footer or source counts do not match.');
            }
            foreach ($inserted as $table => $count) {
                if (DB::table($table)->count() !== $count) {
                    throw new RuntimeException('Destination counts do not match the reconciliation.');
                }
            }
            if ($apply) {
                DB::commit();
                $committed = true;
            }
            $emit(['mode' => $apply ? 'applied' : 'dry-run', 'source' => $seen, 'inserted' => $inserted,
                'skipped' => $skipped, 'review' => $review, 'jobsEnqueued' => 0]);

            return 0;
        } catch (\Throwable $failure) {
            // Do not print SQL bindings or snapshot contents, which may contain password hashes.
            $emit(['line' => $line, 'error' => $failure::class === RuntimeException::class
                ? $failure->getMessage()
                : 'Import failed ('.class_basename($failure).'). Check snapshot format and target schema constraints.']);

            return 1;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (! $committed && $this->files !== []) {
                Storage::disk('local')->delete($this->files);
            }
            $this->files = [];
            if ($locked) {
                DB::selectOne('SELECT RELEASE_LOCK(?)', [$lock]);
            }
            fclose($input);
        }
    }

    private function import(string $table, array $row, string $id, ?string $mediaDir, ?string $mastodonOrigin, bool $apply): ?string
    {
        $data = $this->fields($row, ['createdAt', 'updatedAt']) + ['id' => $this->targetId($id)];
        switch ($table) {
            case 'organizations':
                $data += $this->fields($row, ['name', 'description', 'streakSince', 'deletedAt', 'allowTrial', 'isTrailing', 'shortlink']);
                break;
            case 'users':
                $data += $this->fields($row, ['email', 'providerName', 'name', 'lastName', 'bio', 'audience', 'providerId',
                    'timezone', 'timezoneName', 'lastReadNotifications', 'activated', 'account', 'connectedAccount',
                    'lastOnline', 'deletedAt', 'sendSuccessEmails', 'sendFailureEmails', 'sendStreakEmails']);
                $password = $row['password'];
                $data['password'] = $row['providerName'] === 'LOCAL' && is_string($password)
                    && preg_match('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/D', $password) ? $password : null;
                DB::table($table)->insert($data);

                return match (true) {
                    $row['providerName'] !== 'LOCAL' => 'review:unsupported-login-provider',
                    $data['password'] === null => 'review:password-reset-required',
                    default => null,
                };
            case 'organization_user':
                $data += $this->fields($row, ['disabled', 'role']) + [
                    'user_id' => $this->targetId($this->sourceId($row['userId'])),
                    'organization_id' => $this->targetId($this->sourceId($row['organizationId'])),
                ];
                break;
            case 'social_connections':
                if ($row['deletedAt'] !== null || ! in_array($row['providerIdentifier'], ['bluesky', 'mastodon'], true)) {
                    return 'archived-or-unsupported-channel';
                }
                $account = $row['internalId'];
                if ($row['providerIdentifier'] === 'mastodon') {
                    if ($mastodonOrigin === null || ! preg_match('/\A[0-9]{1,32}\z/', $account)) {
                        return 'mastodon-origin-or-account-unconfirmed';
                    }
                    $account = $this->mastodon->accountId($mastodonOrigin, $account);
                }
                DB::table($table)->insert($data + [
                    'organization_id' => $this->targetId($this->sourceId($row['organizationId'])),
                    'provider' => $row['providerIdentifier'], 'account_id' => $account,
                    'handle' => $row['profile'] ?: $row['name'], 'disabled' => true,
                ]);

                return 'review:reconnect-channel';
            case 'media':
                return $this->media($data, $row, $mediaDir, $apply);
            case 'posts':
                return $this->post($data, $row);
        }

        DB::table($table)->insert($data);

        return null;
    }

    private function media(array $data, array $row, ?string $directory, bool $apply): ?string
    {
        if ($row['deletedAt'] !== null || $row['status'] !== 'ready') {
            return 'archived-or-unready-media';
        }
        $file = $directory ? rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$row['id'] : null;
        if (! $file || ! is_file($file) || ! is_readable($file)) {
            return 'media-file-missing';
        }
        $size = filesize($file);
        $info = $size > 0 && $size <= 976 * 1024 ? @getimagesize($file) : false;
        if (! $info || ! in_array($info['mime'], ['image/jpeg', 'image/png'], true)
            || max($info[0], $info[1]) > 6000) {
            return 'unsupported-media-file';
        }

        $organization = $this->targetId($this->sourceId($row['organizationId']));
        $path = 'social-media/'.$organization.'/'.$data['id'].($info['mime'] === 'image/png' ? '.png' : '.jpg');
        if ($apply) {
            $disk = Storage::disk('local');
            if ($disk->exists($path)) {
                throw new RuntimeException('An import media path already exists in target storage.');
            }
            $stream = fopen($file, 'rb');
            if (! $stream) {
                throw new RuntimeException('Could not open a source media file.');
            }
            $this->files[] = $path;
            try {
                if (! $disk->put($path, $stream)) {
                    throw new RuntimeException('Could not store an imported image.');
                }
            } finally {
                fclose($stream);
            }
        }
        DB::table('media')->insert($data + [
            'organization_id' => $organization, 'disk_path' => $path,
            'original_name' => mb_substr($row['originalName'] ?: $row['name'], 0, 255),
            'mime_type' => $info['mime'], 'width' => $info[0], 'height' => $info[1], 'alt' => $row['alt'],
        ]);
        foreach ($row['pictureUserIds'] as $userId) {
            $updated = DB::table('users')->where('id', $this->targetId($this->sourceId($userId)))
                ->update(['picture_id' => $data['id']]);
            if ($updated !== 1) {
                throw new RuntimeException('A media profile reference could not be resolved.');
            }
        }

        return null;
    }

    private function post(array $data, array $row): ?string
    {
        if ($row['deletedAt'] !== null || $row['parentPostId'] !== null || $row['hasChildren'] || $row['delay']
            || $row['intervalInDays'] !== null || $row['submittedForOrderId'] !== null || $row['submittedForOrganizationId'] !== null) {
            return $row['state'] === 'QUEUE' ? 'queued-post-requires-manual-transfer' : 'archived-or-unsupported-post';
        }
        $organization = $this->targetId($this->sourceId($row['organizationId']));
        $connection = $this->targetId($this->sourceId($row['integrationId']));
        if (! DB::table('social_connections')->where(['id' => $connection, 'organization_id' => $organization])->exists()) {
            return 'post-channel-unavailable';
        }
        $attachments = json_decode($row['image'] ?: '[]', true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($attachments) || ! array_is_list($attachments) || count($attachments) > 4) {
            return 'unsupported-post-attachments';
        }
        $images = [];
        foreach ($attachments as $attachment) {
            $legacyMediaId = $attachment['id'] ?? null;
            if (! is_string($legacyMediaId) || ! preg_match('/^[a-z0-9-]{1,36}$/iD', $legacyMediaId)) {
                return 'post-media-unavailable';
            }
            $mediaId = $this->targetId($legacyMediaId);
            if (isset($images[$mediaId]) || ! DB::table('media')->where(['id' => $mediaId, 'organization_id' => $organization])->exists()) {
                return 'post-media-unavailable';
            }
            $images[$mediaId] = $attachment['alt'] ?? null;
        }

        $state = $row['state'];
        $hasReceipt = $row['releaseId'] || $row['releaseURL'];
        if (! in_array($state, ['QUEUE', 'DRAFT', 'ERROR', 'PUBLISHED'], true)) {
            throw new RuntimeException('Unexpected legacy post state.');
        }
        DB::table('posts')->insert($data + [
            'organization_id' => $organization, 'social_connection_id' => $connection,
            'group_key' => $row['groupSize'] === 1 && preg_match('/^[a-z0-9-]{1,64}$/iD', $row['group']) ? $row['group'] : $data['id'],
            'publish_date' => $this->date($row['publishDate']),
            'state' => $hasReceipt ? 'PUBLISHED' : ($state === 'QUEUE' ? 'DRAFT' : $state),
            'content' => trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/(?:p|div|li)>/i', "\n", $row['content'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'release_id' => $row['releaseId'], 'release_url' => $row['releaseURL'],
        ]);
        $position = 0;
        foreach ($images as $mediaId => $alt) {
            DB::table('post_media')->insert([
                'post_id' => $data['id'], 'media_id' => $mediaId, 'position' => $position++, 'alt' => $alt,
            ]);
        }

        return match (true) {
            $state === 'QUEUE' && (bool) $hasReceipt => 'review:queued-with-provider-receipt',
            $state === 'QUEUE' => 'review:held-schedule',
            $state === 'PUBLISHED' && ! $hasReceipt => 'review:published-without-provider-receipt',
            default => null,
        };
    }

    private function read(string|false $line): array
    {
        $data = $line === false ? null : json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Expected a JSON object in the snapshot.');
        }

        return $data;
    }

    private function fields(array $row, array $keys): array
    {
        $data = [];
        foreach ($keys as $key) {
            $column = Str::snake($key);
            $data[$column] = str_ends_with($column, '_at') || in_array($key, ['streakSince', 'lastOnline', 'lastReadNotifications'], true)
                ? $this->date($row[$key])
                : $row[$key];
        }

        return $data;
    }

    private function sourceId(mixed $id): string
    {
        if (! is_string($id) || ! preg_match('/^[a-z0-9-]{1,36}$/iD', $id)) {
            throw new RuntimeException('Invalid legacy record ID.');
        }

        return $id;
    }

    private function targetId(string $id): string
    {
        return Str::isUuid($id) ? $id : Uuid::uuid5(Uuid::NAMESPACE_URL, 'postiz:prisma:'.$id)->toString();
    }

    private function date(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s.v');
    }
}
