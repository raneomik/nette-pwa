<?php

declare(strict_types=1);

namespace Raneomik\NettePWA\Push;

use Minishlink\WebPush\MessageSentReport;
use Nette\Utils\Json;
use Raneomik\NettePWA\Push\Debug\SendLogger;
use Raneomik\NetteRealtimeContracts\Locale\FixedLocaleSwitcher;
use Raneomik\NetteRealtimeContracts\Locale\LocaleSwitcher;
use Raneomik\NetteRealtimeContracts\Locale\PerLocale;

final readonly class PushSender
{
    /**
     * @param ?SendLogger $logger debug mode only (Tracy panel)
     */
    public function __construct(
        private WebPushFactory $webPushFactory,
        private SubscriptionStorage $storage,
        private LocaleSwitcher $locales = new FixedLocaleSwitcher(),
        private ?SendLogger $logger = null,
    ) {
    }

    /**
     * @param string|list<string> $topics
     * @param Notification|PerLocale $notification a PerLocale (of a Notification) is resolved once per locale of the listeners, the translator
     *                                             in that locale
     * @return list<MessageSentReport> failed deliveries
     */
    public function send(string|array $topics, Notification|PerLocale $notification): array
    {
        $start = hrtime(true);
        $topics = (array) $topics;

        $webPush = null;
        $logged = null;
        $locales = [];
        $recipients = 0;
        // no listener either while VAPID keys are empty: no client could subscribe
        foreach ([] === $topics ? [] : $this->storage->find($topics) as $locale => $subscriptions) {
            $webPush ??= $this->webPushFactory->create();
            $localized = $this->in($notification, (string) $locale);
            $logged ??= $localized;
            $locales[] = $locale;
            $payload = Json::encode($localized);
            foreach ($subscriptions as $subscription) {
                $webPush->queueNotification($subscription, $payload);
                ++$recipients;
            }
        }

        $reports = [];
        foreach ($webPush?->flush() ?? [] as $report) {
            $reports[] = $report;
        }

        if ($this->logger instanceof SendLogger) {
            $logged ??= $this->in($notification, $this->locales->current());
            $this->logger->record($topics, $logged, $recipients, $reports, (hrtime(true) - $start) / 1e6, $locales);
        }

        $failures = [];
        foreach ($reports as $report) {
            if ($report->isSubscriptionExpired()) {
                $this->storage->remove($report->getEndpoint());
                continue;
            }

            if (false === $report->isSuccess()) {
                $failures[] = $report;
            }
        }

        return $failures;
    }

    private function in(Notification|PerLocale $notification, string $locale): Notification
    {
        $value = $notification instanceof PerLocale
            ? $this->locales->inLocale($locale, static fn (): mixed => $notification->in($locale))
            : $notification;

        return $value instanceof Notification
            ? $value
            : throw new \InvalidArgumentException(\sprintf('A PerLocale sent as a push must give a %s, %s given.', Notification::class, get_debug_type($value)));
    }
}
