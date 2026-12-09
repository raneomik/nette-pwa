<?php

declare(strict_types=1);

namespace Raneomik\NettePWA\Push;

/**
 * Payload read by assets/sw.js ("push" event): keep both in sync.
 */
final readonly class Notification implements \JsonSerializable
{
    /**
     * @param ?string $url opened on click (focused if a tab already shows it)
     * @param ?string $tag a newer notification with the same tag (default: the url) replaces the previous one, and pops up again
     * @param bool $always shown even when the page of its url is in front (by default the page is left to show it its own way)
     */
    public function __construct(
        public string $title,
        public ?string $body = null,
        public ?string $url = null,
        public ?string $tag = null,
        public bool $always = false,
    ) {
    }

    /**
     * @return array<string, string|true>
     */
    public function jsonSerialize(): array
    {
        // the defaults (null, false) are left out: sw.js has its own
        return array_filter(
            get_object_vars($this),
            static fn (string|bool|null $value): bool => null !== $value && false !== $value,
        );
    }
}
