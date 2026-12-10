<?php
declare(strict_types=1);
namespace Ficus;

final class PhotoService
{
    public function __construct(private Database $db, private LocalFiles $files, private SignedLinks $links,
        private bool $deletionEnabled = false, private mixed $clock = null)
    {
        $this->clock ??= static fn(): int => (int) floor(microtime(true) * 1000);
    }

    private function defaults(string $uid, bool $wishlist): array
    {
        return ['userId' => $uid, 'isWishlisted' => $wishlist, 'createdAt' => gmdate('Y-m-d\TH:i:s', (int) (($this->clock)() / 1000)).'.000Z',
            'deletedAt' => null, 'hidden' => false, 'pinned' => false]
            + ($wishlist ? [] : ['wateringLog' => [], 'fertilizingLog' => [], 'notes' => []]);
    }

    public function run(string $uid, array $body): array
    {
        $id = $body['plantId'] ?? null;
        if (!Rules::id($id)) throw new ApiError(400, 'Некорректный ID растения.');
        return $this->files->locked($uid, $id, fn() => $this->operation($uid, $id, $body));
    }

    private function committed(string $uid, ?array $plant, array $ticket): array
    {
        $plant = Rules::owned($plant, $uid);
        if (($plant['photoKey'] ?? null) !== $ticket['committedKey']
            || (!empty($ticket['committedThumbKey']) && ($plant['photoThumbKey'] ?? null) !== $ticket['committedThumbKey'])) {
            throw new ApiError(409, 'Фотография уже изменена.');
        }
        return ['photoKey' => $ticket['committedKey']] + (empty($ticket['committedThumbKey']) ? [] : ['photoThumbKey' => $ticket['committedThumbKey']]);
    }

    private function ticket(string $uid, string $plantId, mixed $uploadId): array
    {
        if (!Rules::id($uploadId)) throw new ApiError(400, 'Некорректный ID загрузки.');
        $ticket = $this->db->get('_photoUploads/'.$uploadId);
        if ($ticket === null || ($ticket['uid'] ?? null) !== $uid || ($ticket['plantId'] ?? null) !== $plantId
            || !LocalFiles::owns($uid, $plantId, $ticket['key'] ?? null, 'uploads')) throw new ApiError(403, 'Нет доступа к загрузке.');
        return $ticket;
    }

    private function fresh(?array $plant, array $ticket, string $uid): ?array
    {
        if (($ticket['expiresAt'] ?? 0) < ($this->clock)()) throw new ApiError(410, 'Срок загрузки истёк. Выберите фото ещё раз.');
        if (!empty($ticket['creating'])) {
            if ($plant !== null) throw new ApiError(409, 'Растение уже существует.');
            return null;
        }
        $plant = Rules::owned($plant, $uid, true);
        if (($plant['photoKey'] ?? null) !== ($ticket['previousKey'] ?? null)
            || ($plant['photoThumbKey'] ?? null) !== ($ticket['previousThumbKey'] ?? null)) throw new ApiError(409, 'Фото уже изменено в другой вкладке.');
        return $plant;
    }

    private function operation(string $uid, string $id, array $body): array
    {
        $path = 'plants/'.$id;
        if (!is_string($body['action'] ?? null)) throw new ApiError(400, 'Неизвестная операция.');
        switch ($body['action'] ?? null) {
            case 'read':
                $variant = $body['variant'] ?? 'original';
                if (!in_array($variant, ['original', 'thumbnail'], true)) throw new ApiError(400, 'Некорректный вариант фотографии.');
                $plant = Rules::owned($this->db->get($path), $uid);
                if (empty($plant['photoKey'])) return ['url' => null];
                $key = $variant === 'thumbnail' ? ($plant['photoThumbKey'] ?? $plant['photoKey']) : $plant['photoKey'];
                if (!$key) $key = $plant['photoKey'];
                if (!LocalFiles::owns($uid, $id, $key)) throw new ApiError(409, 'Некорректный ключ фотографии.');
                return ['url' => $this->links->issue('read', ['uid' => $uid, 'plantId' => $id, 'key' => $key], LocalFiles::READ_SECONDS), 'expiresIn' => LocalFiles::READ_SECONDS];

            case 'upload':
                $size = $body['size'] ?? null;
                if (!is_int($size) || $size < 1 || $size > LocalFiles::MAX_BYTES) throw new ApiError(400, 'Фото должно быть не больше 5 МБ.');
                $plant = $this->db->get($path);
                $creating = ($body['creating'] ?? false) === true;
                if ($creating && $plant !== null) throw new ApiError(409, 'Растение уже существует.');
                if (!$creating) $plant = Rules::owned($plant, $uid, true);
                $uploadId = LocalFiles::uuid();
                $key = LocalFiles::prefix($uid, $id).'uploads/'.$uploadId.'.webp';
                $this->db->create('_photoUploads/'.$uploadId, ['uid' => $uid, 'plantId' => $id, 'key' => $key, 'size' => $size, 'creating' => $creating,
                    'previousKey' => $plant['photoKey'] ?? null, 'previousThumbKey' => $plant['photoThumbKey'] ?? null, 'expiresAt' => ($this->clock)() + 15 * 60 * 1000]);
                return ['uploadId' => $uploadId, 'url' => $this->links->issue('upload', ['uid' => $uid, 'plantId' => $id, 'key' => $key, 'size' => $size, 'uploadId' => $uploadId], LocalFiles::UPLOAD_SECONDS), 'expiresIn' => LocalFiles::UPLOAD_SECONDS];

            case 'commit':
                $ticket = $this->ticket($uid, $id, $body['uploadId'] ?? null);
                $plant = $this->db->get($path);
                if (!empty($ticket['committedKey'])) return $this->committed($uid, $plant, $ticket);
                $plant = $this->fresh($plant, $ticket, $uid);
                $wishlist = !empty($ticket['creating']) ? ($body['isWishlisted'] ?? false) === true : Rules::truthy($plant['isWishlisted'] ?? null);
                $fields = Rules::fields($body['fields'] ?? null, $wishlist);
                $keys = $this->files->versions($uid, $id, $ticket['key'], $ticket['size']);
                // Never delete files on ambiguous REST failures: the transaction may have committed.
                return $this->db->transaction(function () use ($uid, $id, $path, $body, $wishlist, $fields, $keys): array {
                    $latestPlant = $this->db->get($path);
                    $latest = $this->ticket($uid, $id, $body['uploadId']);
                    if (!empty($latest['committedKey'])) return $this->committed($uid, $latestPlant, $latest);
                    $latestPlant = $this->fresh($latestPlant, $latest, $uid);
                    if (!empty($latest['creating'])) $this->db->create($path, $fields + $keys + $this->defaults($uid, $wishlist));
                    else {
                        if (Rules::truthy($latestPlant['isWishlisted'] ?? null) !== $wishlist) throw new ApiError(409, 'Растение изменилось.');
                        $this->db->update($path, Rules::feedbackPatch($latestPlant, $fields) + $keys);
                    }
                    $this->db->update('_photoUploads/'.$body['uploadId'], ['committedKey' => $keys['photoKey'], 'committedThumbKey' => $keys['photoThumbKey']]);
                    return $keys;
                });

            case 'link':
                $photo = is_string($body['photo'] ?? null) ? Rules::trim($body['photo']) : null;
                if (!Rules::url($photo)) throw new ApiError(400, 'Введите корректную ссылку на изображение с http:// или https://.');
                // Only store the string; never fetch external URLs (including internal hosts).
                return $this->db->transaction(function () use ($uid, $path, $body, $photo): array {
                    $plant = $this->db->get($path);
                    $creating = ($body['creating'] ?? false) === true;
                    if ($creating && $plant !== null) throw new ApiError(409, 'Растение уже существует.');
                    if (!$creating) $plant = Rules::owned($plant, $uid, true);
                    $wishlist = $creating ? ($body['isWishlisted'] ?? false) === true : Rules::truthy($plant['isWishlisted'] ?? null);
                    $fields = Rules::fields($body['fields'] ?? null, $wishlist);
                    if ($creating) $this->db->create($path, $fields + ['photo' => $photo] + $this->defaults($uid, $wishlist));
                    else $this->db->update($path, Rules::feedbackPatch($plant, $fields) + ['photo' => $photo, 'photoKey' => null, 'photoThumbKey' => null]);
                    return ['photo' => $photo];
                });

            case 'delete':
                if (!$this->deletionEnabled) throw new ApiError(409, 'Окончательное удаление пока отключено.');
                $exists = $this->db->transaction(function () use ($uid, $id, $path): bool {
                    $plant = $this->db->get($path);
                    if ($plant === null) return false;
                    if (($plant['userId'] ?? null) !== $uid) throw new ApiError(403, 'Нет доступа к растению.');
                    if (!Rules::truthy($plant['deletedAt'] ?? null)) throw new ApiError(409, 'Сначала переместите растение в корзину.');
                    foreach (['photoKey', 'photoThumbKey'] as $field) {
                        if (!empty($plant[$field]) && !LocalFiles::owns($uid, $id, $plant[$field])) throw new ApiError(409, 'Некорректный ключ фотографии.');
                    }
                    $this->db->update($path, ['_photoDeleting' => true]);
                    return true;
                });
                if (!$exists) return ['deleted' => true];
                $this->files->deletePlant($uid, $id);
                // The lock blocks all client history writes. Keep the parent on failure for safe retry.
                $this->db->deleteCareEvents($id);
                $this->db->transaction(function () use ($uid, $path): void {
                    $plant = $this->db->get($path);
                    if ($plant === null) return;
                    if (($plant['userId'] ?? null) !== $uid || !Rules::truthy($plant['deletedAt'] ?? null) || !Rules::truthy($plant['_photoDeleting'] ?? null)) throw new ApiError(409, 'Растение изменилось.');
                    $this->db->delete($path);
                });
                return ['deleted' => true];
        }
        throw new ApiError(400, 'Неизвестная операция.');
    }

    public function put(array $claims, string $bytes): void
    {
        $this->files->locked($claims['uid'], $claims['plantId'], function () use ($claims, $bytes): void {
            $ticket = $this->ticket($claims['uid'], $claims['plantId'], $claims['uploadId'] ?? null);
            if (!empty($ticket['committedKey']) || $ticket['key'] !== $claims['key'] || $ticket['size'] !== ($claims['size'] ?? null)) throw new ApiError(409, 'Загрузка уже завершена или изменена.');
            $this->fresh($this->db->get('plants/'.$claims['plantId']), $ticket, $claims['uid']);
            $this->files->accept($ticket['key'], $bytes, $ticket['size']);
        });
    }
}
