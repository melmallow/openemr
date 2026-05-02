<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * Request-scoped memory cache with optional Redis backing (shared).
 */
final class CacheService implements CacheServiceInterface
{
    private const TTL_SECONDS = 120;

    /** @var array<string, mixed> */
    private array $memory = [];

    private ?\Redis $redis = null;

    private bool $redisFailed = false;

    public function __construct(private readonly CopilotConfig $config = new CopilotConfig())
    {
    }

    public function get(string $key): mixed
    {
        if (array_key_exists($key, $this->memory)) {
            return $this->memory[$key];
        }
        $r = $this->redisConnection();
        if ($r === null) {
            return null;
        }
        $raw = $r->get($this->redisKey($key));
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return $decoded;
    }

    public function set(string $key, mixed $value): void
    {
        $this->memory[$key] = $value;
        $r = $this->redisConnection();
        if ($r === null) {
            return;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return;
        }
        $r->setex($this->redisKey($key), self::TTL_SECONDS, $encoded);
    }

    /**
     * Drop cached clinical slices for a patient (best-effort; memory + Redis).
     */
    public function invalidatePatientSlices(string $patientUuid): void
    {
        $suffixes = [
            'demographics:',
            'medications:',
            'problems:',
            'allergies:',
            'labs:',
            'vitals:',
            'encounters:',
            'immunizations:',
        ];
        foreach ($suffixes as $p) {
            $k = $p . $patientUuid;
            unset($this->memory[$k]);
            $r = $this->redisConnection();
            if ($r !== null) {
                $r->del($this->redisKey($k));
            }
        }
    }

    private function redisKey(string $key): string
    {
        return 'oe:copilot:cache:' . hash('sha256', $key);
    }

    private function redisConnection(): ?\Redis
    {
        if ($this->redisFailed || !$this->config->isRedisCacheEnabled()) {
            return null;
        }
        if ($this->redis instanceof \Redis) {
            return $this->redis;
        }
        $url = $this->config->getCopilotRedisUrl();
        if ($url === '') {
            $this->redisFailed = true;
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'redis') {
            $this->redisFailed = true;
            return null;
        }
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? 6379);
        $db = isset($parts['path']) ? (int) trim((string) $parts['path'], '/') : 0;

        try {
            $redis = new \Redis();
            if (!$redis->connect($host, $port, 1.5)) {
                $this->redisFailed = true;
                return null;
            }
            if ($db > 0) {
                $redis->select($db);
            }
            $this->redis = $redis;
            return $this->redis;
        } catch (\Throwable) {
            $this->redisFailed = true;
            return null;
        }
    }
}
