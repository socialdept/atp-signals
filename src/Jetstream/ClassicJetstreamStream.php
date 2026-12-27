<?php

namespace SocialDept\AtpSignals\Jetstream;

use SocialDept\AtpSignals\Events\SignalEvent;
use Throwable;

/**
 * A subscription to a classic (v1) Jetstream instance, for one that has not
 * moved to v2, such as many self-hosted ones. Same filters, batches and
 * cursor handling as JetstreamStream.
 *
 * Classic Jetstream has no kinds filter, so identity and account events come
 * for every repo the DID filter allows. Its cursor is the event's time_us, so
 * each event's seq is its time_us and a caller saves that as its position.
 */
class ClassicJetstreamStream extends JetstreamStream
{
    public function url(?int $cursor): string
    {
        $params = [];

        if ($cursor !== null && $cursor > 0) {
            $params[] = 'cursor='.$cursor;
        }

        foreach ($this->collections as $collection) {
            $params[] = 'wantedCollections='.str_replace('%2A', '*', rawurlencode($collection));
        }

        foreach ($this->dids as $did) {
            $params[] = 'wantedDids='.rawurlencode($did);
        }

        return rtrim($this->url, '/').'/subscribe'.($params === [] ? '' : '?'.implode('&', $params));
    }

    protected function subProtocols(): array
    {
        return [];
    }

    protected function decode(string $frame): array
    {
        $data = json_decode($frame, true);

        if (! is_array($data) || ! isset($data['did'], $data['time_us'], $data['kind'])) {
            return [];
        }

        if ($this->kinds !== [] && ! in_array($data['kind'], $this->kinds, true)) {
            return [];
        }

        try {
            $event = SignalEvent::fromArray(['seq' => (int) $data['time_us']] + $data);
        } catch (Throwable) {
            return [];
        }

        return ['items' => [$event], 'seq' => $event->seq];
    }
}
