<?php

declare(strict_types=1);

namespace Logward\Security;

use Logward\Contracts\LineTransformer;
use Logward\Exceptions\LogwardException;

/**
 * Adds keyed hash chain fields to each line, so deleted, reordered, edited
 * or inserted lines can be detected later with "logward:verify".
 *
 * Each line gets a final "_chain" field:
 *
 *     {...,"_chain":{"kid":"i1","sid":"9f2c...","seq":41,"prev":"...","mac":"..."}}
 *
 *  - sid: a random id for this process's stream of lines. Many PHP workers
 *    append to the same file at once, so one global chain is impossible;
 *    instead every worker keeps its own chain and the verifier checks each.
 *  - seq: position in that stream, starting at 0 with no gaps.
 *  - prev: the mac of the previous line in the stream.
 *  - mac: HMAC SHA256 (truncated to 128 bits) over the line, the key id,
 *    sid, seq and prev, with a secret key.
 *
 * Because the mac is keyed, someone who can edit the file but does not hold
 * the integrity key cannot rebuild a valid chain after changing it.
 *
 * Known limit: removing the last lines of a stream, or a whole stream,
 * leaves a valid chain. Ship logs off the host promptly if that matters.
 */
final class HashChain implements LineTransformer
{
    /** Hex characters kept from the HMAC: 128 bits. */
    public const MAC_LENGTH = 32;

    public const GENESIS = '00000000000000000000000000000000';

    /**
     * Matches the chain suffix. It is anchored to the end of the line, and
     * no field value it captures can contain a quote, so user content
     * inside the record can never be mistaken for it.
     */
    private const SUFFIX_PATTERN = '/,?"_chain":\{"kid":"([A-Za-z0-9_.\-]{1,32})","sid":"([0-9a-f]{16})","seq":(\d{1,19}),"prev":"([0-9a-f]{32})","mac":"([0-9a-f]{32})"\}\}$/';

    private readonly string $streamId;

    private int $sequence = 0;

    private string $previous = self::GENESIS;

    public function __construct(private readonly KeyRing $keys)
    {
        $this->streamId = bin2hex(random_bytes(8));
    }

    public function transform(string $line): string
    {
        $record = rtrim($line, "\n");

        if (! str_starts_with($record, '{') || ! str_ends_with($record, '}')) {
            throw new LogwardException('Logward hash chain needs each line to be a JSON object.');
        }

        // Drop the closing brace and append the chain as the last field.
        $body = substr($record, 0, -1);
        $keyId = $this->keys->currentId();
        $mac = self::mac($this->keys->current(), $body, $keyId, $this->streamId, $this->sequence, $this->previous);

        $chained = $body.($body === '{' ? '' : ',')
            .'"_chain":{"kid":"'.$keyId
            .'","sid":"'.$this->streamId
            .'","seq":'.$this->sequence
            .',"prev":"'.$this->previous
            .'","mac":"'.$mac
            ."\"}}\n";

        $this->sequence++;
        $this->previous = $mac;

        return $chained;
    }

    public function streamId(): string
    {
        return $this->streamId;
    }

    /**
     * Split a line into the original record and its chain fields.
     *
     * "record" is the line without the chain and without the newline.
     * "chain" is null when the line has no chain fields.
     *
     * @return array{record: string, chain: array{kid: string, sid: string, seq: int, prev: string, mac: string, body: string}|null}
     */
    public static function split(string $line): array
    {
        $line = rtrim($line, "\n");

        if (preg_match(self::SUFFIX_PATTERN, $line, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return ['record' => $line, 'chain' => null];
        }

        $body = substr($line, 0, $match[0][1]);

        return [
            'record' => $body.'}',
            'chain' => [
                'kid' => $match[1][0],
                'sid' => $match[2][0],
                'seq' => (int) $match[3][0],
                'prev' => $match[4][0],
                'mac' => $match[5][0],
                'body' => $body,
            ],
        ];
    }

    public static function mac(string $key, string $body, string $keyId, string $streamId, int $sequence, string $previous): string
    {
        $data = $body."\0".$keyId."\0".$streamId."\0".$sequence."\0".$previous;

        return substr(hash_hmac('sha256', $data, $key), 0, self::MAC_LENGTH);
    }
}
