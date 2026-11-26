<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\UpdateStock;
use Aws\Sqs\SqsClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

// Confere, contra o ElasticMQ (emulador local do SQS), o que o
// capítulo 2 afirma sobre o que o Laravel 13.43 envia a uma fila FIFO.
// O comportamento do SQS em si vem da documentação da AWS.
final class SqsFifoTest extends TestCase
{
    private const string FIFO = 'stock.fifo';
    private const string STANDARD = 'emails';

    private SqsClient $sqs;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'sqs',
            'queue.connections.sqs.endpoint' => env('SQS_ENDPOINT'),
        ]);

        $this->sqs = new SqsClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'endpoint' => env('SQS_ENDPOINT'),
            'credentials' => ['key' => 'x', 'secret' => 'x'],
        ]);

        foreach ([self::FIFO, self::STANDARD] as $name) {
            $url = $this->sqs->createQueue([
                'QueueName' => $name,
                'Attributes' => array_filter([
                    'FifoQueue' => str_ends_with($name, '.fifo')
                        ? 'true' : null,
                    'VisibilityTimeout' => '2',
                ]),
            ])->get('QueueUrl');
            $this->sqs->purgeQueue(['QueueUrl' => $url]);
        }
    }

    public function test_o_delay_e_descartado_na_fila_fifo(): void
    {
        PlainJob::dispatch()->onQueue(self::STANDARD)->delay(60);
        PlainJob::dispatch()->onQueue(self::FIFO)->delay(60);

        // na fila comum, o job espera os 60 s
        $this->assertNull(Queue::pop(self::STANDARD));
        // na FIFO, está disponível na hora
        $this->assertNotNull(Queue::pop(self::FIFO));
    }

    public function test_sem_grupo_a_fila_fifo_anda_um_job_por_vez(): void
    {
        PlainJob::dispatch()->onQueue(self::FIFO);
        PlainJob::dispatch()->onQueue(self::FIFO);

        $first = Queue::pop(self::FIFO);
        $this->assertNotNull($first);
        // o grupo dos dois é o nome da queue: o segundo espera o
        // primeiro sair
        $this->assertNull(Queue::pop(self::FIFO));

        $first->delete();
        $this->assertNotNull(Queue::pop(self::FIFO));
    }

    public function test_o_release_segura_o_grupo_inteiro(): void
    {
        PlainJob::dispatch()->onQueue(self::FIFO);
        PlainJob::dispatch()->onQueue(self::FIFO);

        // o primeiro volta à fila com atraso, como num rate limit
        Queue::pop(self::FIFO)->release(1);

        // enquanto ele está invisível, o grupo não entrega nada
        $this->assertNull(Queue::pop(self::FIFO));

        sleep(2);
        $this->assertNotNull(Queue::pop(self::FIFO));
    }

    public function test_grupos_diferentes_andam_em_paralelo(): void
    {
        UpdateStock::dispatch(1, -2, 'a')->onQueue(self::FIFO);
        UpdateStock::dispatch(1, -1, 'b')->onQueue(self::FIFO);
        UpdateStock::dispatch(2, 5, 'c')->onQueue(self::FIFO);

        $received = [
            $this->movement(Queue::pop(self::FIFO)),
            $this->movement(Queue::pop(self::FIFO)),
        ];
        sort($received);

        // o produto 1 entrega "a" e segura "b"; o produto 2 segue
        $this->assertSame(['a', 'c'], $received);
        $this->assertNull(Queue::pop(self::FIFO));
    }

    public function test_o_mesmo_movimento_despachado_de_novo_e_descartado(): void
    {
        UpdateStock::dispatch(1, -2, 'a')->onQueue(self::FIFO);
        UpdateStock::dispatch(1, -2, 'a')->onQueue(self::FIFO);

        Queue::pop(self::FIFO)->delete();

        // mesmo depois de apagado, o id continua valendo na janela
        UpdateStock::dispatch(1, -2, 'a')->onQueue(self::FIFO);

        $this->assertNull(Queue::pop(self::FIFO));
    }

    public function test_a_fifo_entrega_de_novo_depois_do_visibility_timeout(): void
    {
        UpdateStock::dispatch(1, -2, 'a')->onQueue(self::FIFO);

        $first = Queue::pop(self::FIFO);
        $this->assertSame(1, $first->attempts());

        // o worker não apaga o job a tempo (morreu, travou, demorou)
        sleep(3);

        $again = Queue::pop(self::FIFO);
        $this->assertSame($first->getJobId(), $again->getJobId());
        $this->assertSame(2, $again->attempts());
    }

    private function movement(?object $job): string
    {
        $command = unserialize($job->payload()['data']['command']);

        return $command->movementId;
    }
}

final class PlainJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
