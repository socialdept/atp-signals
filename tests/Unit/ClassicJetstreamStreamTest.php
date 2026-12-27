<?php

namespace SocialDept\AtpSignals\Tests\Unit;

use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use React\EventLoop\Factory;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

use SocialDept\AtpSignals\Jetstream\ClassicJetstreamStream;
use SocialDept\AtpSignals\Support\WebSocketConnection;

/**
 * Classic (v1) Jetstream speaks a different URL and frame shape than v2, and
 * its cursor is time_us. A stream that read its frames as v2 would drop every
 * event, and one that saved anything but time_us would resume from the wrong
 * place.
 */
class ClassicJetstreamStreamTest extends TestCase
{
    protected function frame(int $timeUs, string $kind = 'commit'): string
    {
        return json_encode(match ($kind) {
            'commit' => ['did' => 'did:plc:alice', 'time_us' => $timeUs, 'kind' => 'commit', 'commit' => [
                'rev' => '3krev', 'operation' => 'create', 'collection' => 'xyz.statusphere.status', 'rkey' => "r{$timeUs}",
                'record' => ['$type' => 'xyz.statusphere.status', 'status' => '🔥'], 'cid' => 'bafy',
            ]],
            'identity' => ['did' => 'did:plc:alice', 'time_us' => $timeUs, 'kind' => 'identity', 'identity' => [
                'did' => 'did:plc:alice', 'handle' => 'alice.test', 'seq' => 1, 'time' => '2026-10-21T12:00:00.000Z',
            ]],
        });
    }

    /**
     * @param  array<int, string>  $urls
     * @param  array<int, string>  $kinds
     */
    protected function stream(LoopInterface $loop, array &$urls, array $kinds = []): ClassicJetstreamStream
    {
        $connections = function () use ($loop, &$urls) {
            return new class ($loop, $urls) extends WebSocketConnection {
                public function __construct(LoopInterface $loop, protected array &$urls)
                {
                    parent::__construct($loop);
                }

                public function connect(string $url, array $subProtocols = []): PromiseInterface
                {
                    $this->urls[] = $url;

                    return resolve(null);
                }

                public function close(int $code = 1000, string $reason = ''): void
                {
                    ($this->onClose)($code, $reason);
                }
            };
        };

        return new ClassicJetstreamStream('wss://jetstream.example', ['xyz.statusphere.*'], [], $kinds, 10, 0.05, 0, 1, $connections);
    }

    #[Test]
    public function it_builds_the_classic_subscribe_url(): void
    {
        $stream = new ClassicJetstreamStream('wss://jetstream.example/', ['xyz.statusphere.*', 'app.bsky.feed.like'], ['did:plc:alice'], ['commit']);

        $this->assertSame(
            'wss://jetstream.example/subscribe?cursor=1798353208097976&wantedCollections=xyz.statusphere.*&wantedCollections=app.bsky.feed.like&wantedDids=did%3Aplc%3Aalice',
            $stream->url(1798353208097976),
        );
        $this->assertSame('wss://jetstream.example/subscribe', (new ClassicJetstreamStream('wss://jetstream.example'))->url(null));
    }

    #[Test]
    public function it_reads_classic_frames_with_time_us_as_the_seq(): void
    {
        $loop = Factory::create();
        $urls = [];
        $batches = [];
        $stream = $this->stream($loop, $urls)->onBatch(function (array $events, ?int $seq) use (&$batches) {
            $batches[] = [array_map(fn ($event) => [$event->kind, $event->seq], $events), $seq];
        });

        $loop->futureTick(function () use ($stream) {
            $stream->receive($this->frame(1798353208097976));
            $stream->receive('{"not":"an event"}');
            $stream->receive($this->frame(1798353208097990, 'identity'));
        });
        $loop->addTimer(0.15, fn () => $stream->stop());
        $stream->start(fn () => 1798353208000000);

        $this->assertSame([[[['commit', 1798353208097976], ['identity', 1798353208097990]], 1798353208097990]], $batches);
        $this->assertStringContainsString('cursor=1798353208000000', $urls[0]);
    }

    #[Test]
    public function it_drops_kinds_the_caller_did_not_ask_for(): void
    {
        $loop = Factory::create();
        $urls = [];
        $kinds = [];
        $stream = $this->stream($loop, $urls, ['commit'])->onBatch(function (array $events) use (&$kinds) {
            array_push($kinds, ...array_map(fn ($event) => $event->kind, $events));
        });

        $loop->futureTick(function () use ($stream) {
            $stream->receive($this->frame(1, 'identity'));
            $stream->receive($this->frame(2));
        });
        $loop->addTimer(0.15, fn () => $stream->stop());
        $stream->start(fn () => null);

        $this->assertSame(['commit'], $kinds);
    }
}
