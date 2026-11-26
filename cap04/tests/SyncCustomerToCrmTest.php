<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncCustomerToCrm;
use App\Models\Customer;
use Illuminate\Http\Client\RequestException;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Confere os caminhos do job do capítulo 4: 429 vira release com o
// Retry-After, 4xx e cliente apagado falham sem retry e 5xx lança a
// exceção (o worker faz o retry com o backoff).
final class SyncCustomerToCrmTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.crm.url' => 'https://crm.test',
        ]);

        Schema::create('customers', function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        Customer::create(['name' => 'Ana', 'email' => 'a@x.test']);
    }

    private function process(SyncCustomerToCrm $job): void
    {
        // passa pelos middlewares, como o worker faz
        (new Pipeline($this->app))
            ->send($job)
            ->through($job->middleware())
            ->then(fn (SyncCustomerToCrm $job) => $job->handle());
    }

    public function test_429_libera_com_retry_after(): void
    {
        Http::fake(['*' => Http::response('', 429, [
            'Retry-After' => '120',
        ])]);

        $job = (new SyncCustomerToCrm(1))->withFakeQueueInteractions();
        $this->process($job);

        $job->assertReleased(delay: 120);
        $job->assertNotFailed();
    }

    public function test_retry_after_em_data_usa_60(): void
    {
        // o (int) de uma data HTTP dá 0, e o ?: cai nos 60 s
        Http::fake(['*' => Http::response('', 429, [
            'Retry-After' => 'Wed, 25 Nov 2026 14:00:00 GMT',
        ])]);

        $job = (new SyncCustomerToCrm(1))->withFakeQueueInteractions();
        $this->process($job);

        $job->assertReleased(delay: 60);
    }

    public function test_4xx_falha_sem_retry(): void
    {
        Http::fake(['*' => Http::response('', 422)]);

        $job = (new SyncCustomerToCrm(1))->withFakeQueueInteractions();

        try {
            $this->process($job);
            $this->fail('esperava RequestException');
        } catch (RequestException) {
        }

        $job->assertFailed();
    }

    public function test_cliente_apagado_falha_sem_retry(): void
    {
        Http::fake();
        Customer::query()->delete();

        $job = (new SyncCustomerToCrm(1))->withFakeQueueInteractions();
        $this->process($job);

        // falha na hora, sem chamar o CRM e sem release
        $job->assertFailedWith('cliente 1 não existe');
        $job->assertNotReleased();
        Http::assertNothingSent();
    }

    public function test_5xx_lanca_para_o_worker_tentar_de_novo(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $job = (new SyncCustomerToCrm(1))->withFakeQueueInteractions();

        try {
            $this->process($job);
            $this->fail('esperava RequestException');
        } catch (RequestException) {
        }

        $job->assertNotFailed();
        $job->assertNotReleased();
    }

    public function test_408_e_409_seguem_para_o_retry(): void
    {
        foreach ([408, 409] as $status) {
            Http::fake(['*' => Http::response('', $status)]);

            $job = (new SyncCustomerToCrm(1))
                ->withFakeQueueInteractions();

            try {
                $this->process($job);
                $this->fail("esperava RequestException no {$status}");
            } catch (RequestException) {
            }

            // não falha na hora: a exceção chega ao worker
            $job->assertNotFailed();
            $job->assertNotReleased();
        }
    }

    public function test_backoff_tem_jitter_dentro_da_faixa(): void
    {
        $backoff = (new SyncCustomerToCrm(1))->backoff();

        foreach ([10, 30, 90, 270] as $i => $base) {
            $this->assertGreaterThanOrEqual($base, $backoff[$i]);
            $this->assertLessThanOrEqual(2 * $base, $backoff[$i]);
        }
    }
}
