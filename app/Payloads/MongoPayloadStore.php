<?php

namespace App\Payloads;

use App\Models\Event;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\Binary;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;

/**
 * Keeps bodies in the MongoDB "payloads" collection, one document per event, with the event id as _id.
 * Bodies are stored as BSON binary so every byte survives, including bytes that are not valid UTF-8.
 * A TTL index on received_at deletes documents after the retention period.
 */
class MongoPayloadStore implements PayloadStore
{
    /**
     * Saves the event first, so a duplicate event fails before anything is written to MongoDB.
     * Call it inside the transaction that saves the event: when MongoDB fails, the event is rolled back.
     */
    public function put(Event $event, string $body): void
    {
        $event->id = $event->getKey() ?? $event->newUniqueId();
        $event->payload_ref = $event->id;
        $event->save();

        $this->payloads()->replaceOne(['_id' => $event->id], [
            '_id' => $event->id,
            'team_id' => $event->team_id,
            'headers' => $event->headers,
            'body' => new Binary($body, Binary::TYPE_GENERIC),
            'received_at' => new UTCDateTime($event->received_at),
        ], ['upsert' => true]);
    }

    public function get(Event $event): ?string
    {
        if ($event->payload_ref === null) {
            return null;
        }

        $document = $this->payloads()->findOne(
            ['_id' => $event->payload_ref],
            ['projection' => ['body' => 1], 'typeMap' => ['root' => 'array']],
        );

        return is_array($document) && $document['body'] instanceof Binary ? $document['body']->getData() : null;
    }

    /**
     * Which of the given payload refs still have a document.
     *
     * @param  array<int, string>  $refs
     * @return array<int, string>
     */
    public function stored(array $refs): array
    {
        if ($refs === []) {
            return [];
        }

        return array_map(strval(...), $this->payloads()->distinct('_id', ['_id' => ['$in' => array_values($refs)]]));
    }

    private function payloads(): Collection
    {
        /** @var Connection $connection */
        $connection = DB::connection('mongodb');

        return $connection->getCollection('payloads');
    }
}
