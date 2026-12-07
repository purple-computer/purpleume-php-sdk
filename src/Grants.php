<?php

declare(strict_types=1);

namespace Purpleume;

/**
 * What a participant may do (the token claim `grants`). A member left `null` is not written into
 * the token and is allowed.
 *
 * ```php
 * new Grants(publish: false);                                       // a viewer
 * new Grants(subscribe: false, sources: ['camera', 'microphone']);  // a WHIP encoder
 * ```
 */
final class Grants implements \JsonSerializable
{
    /**
     * @param bool|null         $publish   may publish tracks
     * @param bool|null         $subscribe may receive the tracks of others
     * @param list<string>|null $sources   sources that may be published: `camera`, `microphone`,
     *                                     `screen`; `[]` allows none at all
     * @param bool|null         $message   may send messages to the room (receiving needs no grant)
     */
    public function __construct(
        public readonly ?bool $publish = null,
        public readonly ?bool $subscribe = null,
        public readonly ?array $sources = null,
        public readonly ?bool $message = null,
    ) {
    }

    /**
     * The members that are set, in wire order.
     *
     * @return array<string, bool|list<string>>
     */
    public function toArray(): array
    {
        $out = [];
        if ($this->publish !== null) {
            $out['publish'] = $this->publish;
        }
        if ($this->subscribe !== null) {
            $out['subscribe'] = $this->subscribe;
        }
        if ($this->sources !== null) {
            $out['sources'] = $this->sources;
        }
        if ($this->message !== null) {
            $out['message'] = $this->message;
        }

        return $out;
    }

    /**
     * A JSON object, `{}` when nothing is set.
     */
    public function jsonSerialize(): object
    {
        return (object) $this->toArray();
    }
}
