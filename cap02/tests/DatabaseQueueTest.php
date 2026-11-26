<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendOrderConfirmation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

// Confere, contra um Postgres real, o que o capítulo 2 afirma sobre o
// driver database no Laravel 13.43: o job despachado numa transação
// entra nela quando a queue usa a mesma conexão do banco.
final class DatabaseQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            // outra conexão para o mesmo banco: outro processo, como
            // um worker em outro servidor
            'database.connections.other' => config('database.connections.pgsql'),
            // a conexão de queue que esse worker usaria
            'queue.connections.other_queue' => [
                'driver' => 'database',
                'connection' => 'other',
                'table' => 'jobs',
                'queue' => 'default',
                'retry_after' => 90,
            ],
        ]);
        DB::table('jobs')->delete();
    }

    private function jobsSeenByOther(): int
    {
        return DB::connection('other')->table('jobs')->count();
    }

    public function test_o_job_some_quando_a_transacao_e_desfeita(): void
    {
        try {
            DB::transaction(function (): void {
                SendOrderConfirmation::dispatch(1);

                throw new RuntimeException('falha depois do dispatch');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Queue::size());
        $this->assertSame(0, $this->jobsSeenByOther());
    }

    public function test_nenhum_worker_ve_o_job_antes_do_commit(): void
    {
        DB::transaction(function (): void {
            SendOrderConfirmation::dispatch(1);

            // dentro da transação, a própria conexão vê o job...
            $this->assertSame(1, Queue::size());
            // ...e um worker, em outra conexão, ainda não
            $this->assertSame(0, $this->jobsSeenByOther());
            $this->assertNull(Queue::connection('other_queue')->pop());
        });

        $this->assertSame(1, $this->jobsSeenByOther());
    }

    public function test_com_outra_conexao_o_job_fica_depois_do_rollback(): void
    {
        config(['queue.connections.database.connection' => 'other']);

        try {
            DB::transaction(function (): void {
                SendOrderConfirmation::dispatch(1);

                throw new RuntimeException('falha depois do dispatch');
            });
        } catch (RuntimeException) {
        }

        // a transação era da conexão padrão; o job foi pela outra
        $this->assertSame(1, $this->jobsSeenByOther());
    }

    public function test_o_worker_pega_o_job_com_skip_locked(): void
    {
        SendOrderConfirmation::dispatch(1);

        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $job = Queue::pop();

        $this->assertNotNull($job);
        $this->assertNotEmpty(array_filter(
            $sql,
            fn (string $s): bool => stripos($s, 'for update skip locked') !== false,
        ));
    }
}
