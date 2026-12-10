<?php
declare(strict_types=1);
namespace Ficus;

use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\ClientInterface;

final class Firestore implements Database
{
    private ?string $transactionId = null;
    private array $writes = [];
    private ?string $token = null;
    private readonly string $base;

    public function __construct(private ClientInterface $http, private ServiceAccountCredentials $credentials, string $project)
    {
        if (!preg_match('/\A[a-z][a-z0-9-]{4,62}\z/D', $project)) throw new \RuntimeException('Invalid project configuration');
        $this->base = "projects/$project/databases/(default)/documents";
    }

    private function request(string $method, string $suffix, ?array $body = null, array $query = []): array
    {
        if ($this->token === null) {
            $token = $this->credentials->fetchAuthToken();
            $this->token = $token['access_token'] ?? throw new \RuntimeException('Google authentication failed');
        }
        $options = ['headers' => ['Authorization' => 'Bearer '.$this->token], 'http_errors' => false,
            'connect_timeout' => 10, 'timeout' => 30, 'allow_redirects' => false, 'query' => $query];
        if ($body !== null) $options['json'] = $body;
        $response = $this->http->request($method, 'https://firestore.googleapis.com/v1/'.$this->base.$suffix, $options);
        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        if ($status === 404 && $method === 'GET') return [];
        if ($status >= 300) {
            // Never propagate Google response bodies, document names or credentials.
            throw new \RuntimeException('Firestore request failed', ($data['error']['status'] ?? '') === 'ABORTED' ? 409 : $status);
        }
        return $data;
    }

    public static function encode(mixed $value): array
    {
        return match (true) {
            $value === null => ['nullValue' => null],
            is_bool($value) => ['booleanValue' => $value],
            is_int($value) => ['integerValue' => (string) $value],
            is_float($value) => ['doubleValue' => $value],
            is_string($value) => ['stringValue' => $value],
            is_array($value) && array_is_list($value) => ['arrayValue' => ['values' => array_map(self::encode(...), $value)]],
            is_array($value) => ['mapValue' => ['fields' => array_map(self::encode(...), $value)]],
            default => throw new \RuntimeException('Unsupported Firestore value'),
        };
    }

    public static function decode(array $value): mixed
    {
        foreach (['stringValue', 'booleanValue', 'doubleValue', 'timestampValue', 'referenceValue', 'bytesValue', 'geoPointValue'] as $type) {
            if (array_key_exists($type, $value)) return $value[$type];
        }
        if (isset($value['integerValue'])) return (int) $value['integerValue'];
        if (isset($value['arrayValue'])) return array_map(self::decode(...), $value['arrayValue']['values'] ?? []);
        if (isset($value['mapValue'])) return array_map(self::decode(...), $value['mapValue']['fields'] ?? []);
        if (array_key_exists('nullValue', $value)) return null;
        throw new \RuntimeException('Unsupported Firestore response');
    }

    private function path(string $path): string
    {
        if ($path !== '_careHistoryRollout/enforced' && !preg_match('/\A(plants|_photoUploads)\/[A-Za-z0-9_-]{1,128}\z/D', $path)) throw new \RuntimeException('Invalid document path');
        return $path;
    }

    public function get(string $path): ?array
    {
        $data = $this->request('GET', '/'.$this->path($path), null,
            $this->transactionId === null ? [] : ['transaction' => $this->transactionId]);
        return isset($data['name']) ? array_map(self::decode(...), $data['fields'] ?? []) : null;
    }

    public function create(string $path, array $data): void { $this->write($path, $data, false); }
    public function update(string $path, array $data): void { $this->write($path, $data, true); }

    private function write(string $path, array $data, bool $exists): void
    {
        $write = ['update' => ['name' => $this->base.'/'.$this->path($path), 'fields' => array_map(self::encode(...), $data)],
            'currentDocument' => ['exists' => $exists]];
        if ($exists) $write['updateMask'] = ['fieldPaths' => array_keys($data)];
        if ($this->transactionId !== null) $this->writes[] = $write;
        else $this->request('POST', ':commit', ['writes' => [$write]]);
    }

    public function delete(string $path): void
    {
        if ($this->transactionId === null) throw new \RuntimeException('Deletion requires transaction');
        $this->writes[] = ['delete' => $this->base.'/'.$this->path($path)];
    }

    public function deleteCareEvents(string $plantId): void
    {
        if ($this->transactionId !== null) throw new \RuntimeException('Cleanup must run after locking');
        $parent = $this->path('plants/'.$plantId);
        do {
            $page = $this->request('GET', '/'.$parent.'/careEvents', null, ['pageSize' => 100]);
            $documents = $page['documents'] ?? [];
            $writes = [];
            foreach ($documents as $document) {
                $name = $document['name'] ?? '';
                $prefix = $this->base.'/'.$parent.'/careEvents/';
                if (!str_starts_with($name, $prefix) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', substr($name, strlen($prefix)))) throw new \RuntimeException('Invalid history path');
                $writes[] = ['delete' => $name];
            }
            if ($writes !== []) $this->request('POST', ':commit', ['writes' => $writes]);
        } while ($documents !== []);
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->transactionId !== null) throw new \RuntimeException('Nested transaction');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->transactionId = $this->request('POST', ':beginTransaction', ['options' => ['readWrite' => new \stdClass()]])['transaction'];
            $this->writes = [];
            try {
                $result = $callback($this);
                $this->request('POST', ':commit', ['transaction' => $this->transactionId, 'writes' => $this->writes]);
                return $result;
            } catch (\Throwable $error) {
                try { $this->request('POST', ':rollback', ['transaction' => $this->transactionId]); } catch (\Throwable) { /* Sanitized by HTTP boundary. */ }
                // Retry only explicit transaction aborts. Never retry ambiguous network commits here.
                if ($error instanceof ApiError || $error->getCode() !== 409 || $attempt === 4) throw $error;
                usleep(random_int(10000, 50000) * ($attempt + 1));
            } finally {
                $this->transactionId = null;
                $this->writes = [];
            }
        }
        throw new \RuntimeException('Transaction retries exhausted');
    }
}
