<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendOrderConfirmation;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Predis\Response\ServerException;
use Tests\TestCase;

// Confere, contra um Redis real com pouca memória, o que o capítulo 2
// afirma sobre as políticas de eviction com a configuração padrão do
// Laravel 13.43: queue no banco 0 e cache no banco 1 do mesmo Redis.
final class RedisEvictionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'redis', 'cache.default' => 'redis']);
        $this->redis('flushall');
        $this->redis('config', 'set', 'maxmemory', '4mb');
        // zera o evicted_keys, que o flushall não zera
        $this->redis('config', 'resetstat');
        DB::table('failed_jobs')->delete();
    }

    protected function tearDown(): void
    {
        $this->setEnv('REDIS_CACHE_HOST', null);
        $this->redis('flushall');
        $this->redis('config', 'set', 'maxmemory', '0');
        $this->redis('config', 'set', 'maxmemory-policy', 'noeviction');

        parent::tearDown();
    }

    private function redis(string ...$args): mixed
    {
        return Redis::connection()->executeRaw($args);
    }

    private function policy(string $policy): void
    {
        $this->redis('config', 'set', 'maxmemory-policy', $policy);
    }

    private function evictedKeys(): int
    {
        preg_match('/evicted_keys:(\d+)/', $this->redis('info', 'stats'), $m);

        return (int) $m[1];
    }

    // o uso normal do cache: entradas com prazo, bem mais que a memória
    private function fillCache(int $entries = 20000): void
    {
        foreach (range(1, $entries) as $i) {
            Cache::put("product:{$i}", str_repeat('x', 500), 3600);
        }
    }

    public function test_cache_e_queue_dividem_o_mesmo_redis_por_padrao(): void
    {
        $queue = config('database.redis.default');
        $cache = config('database.redis.cache');

        $this->assertSame($queue['host'], $cache['host']);
        $this->assertNotSame($queue['database'], $cache['database']);
        // o lock do cache (unique, WithoutOverlapping) fica no banco
        // da queue
        $this->assertSame(
            'default',
            config('cache.stores.redis.lock_connection'),
        );
    }

    public function test_allkeys_lru_apaga_a_fila_inteira_sem_falha(): void
    {
        $this->policy('allkeys-lru');

        foreach (range(1, 500) as $id) {
            SendOrderConfirmation::dispatch($id);
        }
        $this->assertSame(500, Queue::size());

        $this->fillCache();

        // a fila é uma lista, uma chave só: sai inteira
        $this->assertSame(0, Queue::size());
        $this->assertSame(0, Redis::exists('queues:default'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertGreaterThan(0, $this->evictedKeys());
    }

    public function test_noeviction_faz_o_dispatch_e_o_cache_falharem(): void
    {
        $this->policy('noeviction');

        foreach (range(1, 50) as $id) {
            SendOrderConfirmation::dispatch($id);
        }

        try {
            $this->fillCache();
            $this->fail('o cache deveria falhar com a memória cheia');
        } catch (ServerException $e) {
            $this->assertStringStartsWith('OOM command not allowed', $e->getMessage());
        }

        try {
            SendOrderConfirmation::dispatch(51);
            $this->fail('o dispatch deveria falhar com a memória cheia');
        } catch (ServerException $e) {
            $this->assertStringStartsWith('OOM command not allowed', $e->getMessage());
        }

        // o que já estava na fila continua lá
        $this->assertSame(50, Queue::size());
        $this->assertSame(0, $this->evictedKeys());
    }

    public function test_volatile_lru_apaga_o_lock_do_unique_e_mantem_a_fila(): void
    {
        $this->policy('volatile-lru');

        foreach (range(1, 50) as $id) {
            SendOrderConfirmation::dispatch($id);
        }
        RebuildSearchIndex::dispatch();
        RebuildSearchIndex::dispatch();
        // o segundo foi descartado pelo lock do unique
        $this->assertSame(51, Queue::size());

        $this->fillCache();

        // a fila não tem TTL e fica; o lock tem e saiu
        RebuildSearchIndex::dispatch();
        $this->assertSame(52, Queue::size());
        $this->assertGreaterThan(0, $this->evictedKeys());
    }

    public function test_com_o_cache_noutro_redis_a_fila_e_o_lock_ficam(): void
    {
        $this->policy('noeviction');
        // o RedisManager lê a config no boot: a app sobe de novo com o
        // cache no Redis dele, como num .env de produção
        $this->setEnv('REDIS_CACHE_HOST', 'redis-cache');
        $this->refreshApplication();
        config(['queue.default' => 'redis', 'cache.default' => 'redis']);

        $cache = Redis::connection('cache');
        $cache->executeRaw(['flushall']);
        $cache->executeRaw(['config', 'set', 'maxmemory', '4mb']);
        $cache->executeRaw(['config', 'set', 'maxmemory-policy', 'allkeys-lru']);
        $cache->executeRaw(['config', 'resetstat']);

        foreach (range(1, 500) as $id) {
            SendOrderConfirmation::dispatch($id);
        }
        RebuildSearchIndex::dispatch();

        $this->fillCache();

        // o Redis do cache apagou chaves...
        preg_match(
            '/evicted_keys:(\d+)/',
            $cache->executeRaw(['info', 'stats']),
            $m,
        );
        $this->assertGreaterThan(0, (int) $m[1]);
        // ...e a fila e o lock do unique, no Redis da queue, ficaram
        RebuildSearchIndex::dispatch();
        $this->assertSame(501, Queue::size());
        $this->assertSame(0, $this->evictedKeys());

        $cache->executeRaw(['flushall']);
        $cache->executeRaw(['config', 'set', 'maxmemory', '0']);
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    public function test_volatile_lru_sem_chave_com_ttl_age_como_noeviction(): void
    {
        $this->policy('volatile-lru');

        $this->expectException(ServerException::class);

        foreach (range(1, 20000) as $id) {
            // sem prazo: nada que o volatile-lru possa apagar
            Cache::forever("setting:{$id}", str_repeat('x', 500));
        }
    }
}

#[UniqueFor(3600)]
final class RebuildSearchIndex implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function handle(): void {}
}
