<?php

declare(strict_types=1);

namespace Raneomik\NettePWA\Bridge\DI;

use Contributte\Translation\Translator;
use Minishlink\WebPush\WebPush;
use Nette\Application\Routers\Route;
use Nette\DI\Attributes\Hook;
use Nette\DI\CompilerExtension;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\FactoryDefinition;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\Expressions\Reference;
use Nette\DI\Extensions\SearchExtension;
use Nette\DI\Helpers;
use Nette\DI\InvalidConfigurationException;
use Nette\DI\Phase;
use Nette\Routing\Router;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Raneomik\NettePWA\Action\ManifestAction;
use Raneomik\NettePWA\Action\ServiceWorkerAction;
use Raneomik\NettePWA\Action\SubscribeAction;
use Raneomik\NettePWA\Bridge\Latte\PWALatteExtension;
use Raneomik\NettePWA\Bridge\Tracy\PWAPanel;
use Raneomik\NettePWA\Manifest\ManifestInspector;
use Raneomik\NettePWA\Manifest\ManifestProvider;
use Raneomik\NettePWA\Manifest\Value\Display;
use Raneomik\NettePWA\Manifest\Value\Icon;
use Raneomik\NettePWA\Manifest\Value\Manifest;
use Raneomik\NettePWA\Push\Debug\SendLogger;
use Raneomik\NettePWA\Push\PushSender;
use Raneomik\NettePWA\Push\PushServices;
use Raneomik\NettePWA\Push\Storage\DatabaseStorage;
use Raneomik\NettePWA\Push\SubscriptionStorage;
use Raneomik\NettePWA\Push\WebPushFactory;
use Raneomik\NetteRealtimeContracts\Locale\ContributteLocaleSwitcher;
use Raneomik\NetteRealtimeContracts\Locale\FixedLocaleSwitcher;
use Raneomik\NetteRealtimeContracts\Locale\LocaleSwitcher;
use Raneomik\NetteRealtimeContracts\Topic\AllowedTopics;
use Raneomik\NetteRealtimeContracts\Topic\TopicAuthorizer;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * pwa:
 *     manifest: {name: ..., icons: [...]}     # served at /manifest.webmanifest
 *     serviceWorker: %appDir%/../assets/sw.js # optional, served at /sw.js
 *     push: {vapid: {publicKey: ..., privateKey: ...}, topics: [news, 'room/*']} # optional: Web Push + /pwa/push/subscribe
 *     debugger: true                          # Tracy panel, default %debugMode%
 */
final class PWAExtension extends CompilerExtension
{
    #[\Override]
    public function getConfigSchema(): Schema
    {
        return Expect::structure([
            'manifest' => Expect::structure([
                'name' => Expect::string()->required(),
                'shortName' => Expect::string(),
                'description' => Expect::string(),
                'id' => Expect::string(),
                'startUrl' => Expect::string('/'),
                'scope' => Expect::string('/'),
                'display' => Expect::enum(Display::class)->default(Display::Standalone),
                'orientation' => Expect::string(),
                'lang' => Expect::string(),
                'backgroundColor' => Expect::string(),
                'themeColor' => Expect::string(),
                'icons' => Expect::listOf(Expect::structure([
                    'src' => Expect::string()->required(), // "img:icon" (Nette Assets) or a URL
                    'sizes' => Expect::string(),
                    'type' => Expect::string(),
                    'purpose' => Expect::string(),
                ])->castTo(Icon::class)),
                'extra' => Expect::array(), // raw manifest members, merged as is
            ])->castTo(Manifest::class)->required(),
            'serviceWorker' => Expect::string($this->packageServiceWorker()),
            'push' => Expect::anyOf(null, Expect::structure([
                'vapid' => Expect::structure([
                    // empty = push off: {pwaHead()} hides the opt-in, nothing can subscribe
                    'publicKey' => Expect::string()->required()->dynamic(),
                    'privateKey' => Expect::string()->required()->dynamic(),
                    'subject' => Expect::string('%baseUrl%')->dynamic(), // mailto: or https://
                ]),
                'ttl' => Expect::int(2419200), // seconds the push service keeps it for an offline device
                'urgency' => Expect::anyOf('very-low', 'low', 'normal', 'high')->nullable(),
                'timeout' => Expect::float(3.0), // per push service call, during the request
                'table' => Expect::string('push_subscriptions'), // default storage only
                'pushServices' => Expect::listOf('string')->default(PushServices::Defaults)->mergeDefaults(false),
                'subscribeAtPath' => Expect::string()->default(SubscribeAction::DefaultPath), // POST subscribe, PUT rotate, DELETE unsubscribe
                'topics' => Expect::listOf('string')->nullable()->default(null), // allowed topics ("room/*"): a TopicAuthorizer, shared with nette-mercure
            ]))->default(null), // null = no push services, no subscribe route
            'debugger' => Expect::bool()->nullable(), // Tracy panel; null = %debugMode%
        ]);
    }

    #[Hook(Phase::Register)]
    private function register(ContainerBuilder $builder): void
    {
        /** @var \stdClass $config */
        $config = $this->getConfig();

        $builder->addDefinition($this->prefix('manifest'))
            ->setCreator(ManifestProvider::class, [
                $config->manifest,
            ]);
        $builder->addDefinition($this->prefix('manifestAction'))
            ->setCreator(ManifestAction::class)
            ->setAutowired(false);
        $builder->addDefinition($this->prefix('serviceWorkerAction'))
            ->setCreator(ServiceWorkerAction::class, [$config->serviceWorker])
            ->setAutowired(false);

        if (null === $config->push) {
            return;
        }

        $push = $config->push;
        // a schema default is not expanded like the app's own config: '%baseUrl%' (a dynamic parameter) would stay literal
        $push->vapid->subject = Helpers::expand($push->vapid->subject, $builder->parameters);

        $builder->addDefinition($this->prefix('httpClient'))
            ->setCreator(Psr18Client::class, [
                new Statement([HttpClient::class, 'create'], [[
                    'timeout' => $push->timeout,
                    'max_duration' => $push->timeout,
                ]]),
            ])
            ->setAutowired(false);

        // a generated factory, not a WebPush service: see WebPushFactory
        $builder->addFactoryDefinition($this->prefix('webPushFactory'))
            ->setImplement(WebPushFactory::class)
            ->getResultDefinition()
            ->setCreator(WebPush::class, [
                'auth' => [
                    'VAPID' => [
                        'subject' => $push->vapid->subject,
                        'publicKey' => $push->vapid->publicKey,
                        'privateKey' => $push->vapid->privateKey,
                    ],
                ],
                'defaultOptions' => [
                    // WebPush::setDefaultOptions() takes a null urgency as unset
                    'TTL' => $push->ttl,
                    'urgency' => $push->urgency,
                ],
                'client' => new Reference($this->prefix('httpClient')),
                'requestFactory' => new Reference($this->prefix('httpClient')),
                'streamFactory' => new Reference($this->prefix('httpClient')),
            ]);

        $builder->addDefinition($this->prefix('pushServices'))
            ->setCreator(PushServices::class, [$push->pushServices]);
        $builder->addDefinition($this->prefix('sender'))
            ->setCreator(PushSender::class);
        $builder->addDefinition($this->prefix('subscribeAction'))
            ->setCreator(SubscribeAction::class)
            ->setAutowired(false);
    }

    /**
     * the app's own implementations win, including those found by "search:"; defaults otherwise
     */
    #[Hook(Phase::Discover, after: SearchExtension::class)]
    private function discover(ContainerBuilder $builder): void
    {
        /** @var \stdClass $config */
        $config = $this->getConfig();

        if (null !== $config->push && [] === $builder->findByType(SubscriptionStorage::class)) {
            $builder->addDefinition($this->prefix('storage'))
                ->setCreator(DatabaseStorage::class, [
                    'table' => $config->push->table,
                ]);
        }
    }

    #[Hook(Phase::Modify)]
    private function modify(ContainerBuilder $builder): void
    {
        /** @var \stdClass $config */
        $config = $this->getConfig();

        $routes = [
            'manifest.webmanifest' => 'manifestAction',
            'sw.js' => 'serviceWorkerAction',
        ];

        if (null !== $config->push) {
            // no "allow all" default: it would let anyone receive anyone's pushes. One TopicAuthorizer: yours,
            // 'push: topics' or 'mercure: topics' (registered in its Register phase, so seen here whatever the order)
            $authorizers = $builder->findByType(TopicAuthorizer::class);
            if (null !== $config->push->topics) {
                if ([] !== $authorizers) {
                    throw new InvalidConfigurationException(\sprintf(
                        "'%s: push: topics' declares a %s, but there is another one (yours, or 'mercure: topics'): keep one.",
                        $this->name,
                        TopicAuthorizer::class,
                    ));
                }

                $builder->addDefinition($this->prefix('topicAuthorizer'))
                    ->setType(TopicAuthorizer::class)
                    ->setCreator(AllowedTopics::class, [$config->push->topics]);
            } elseif ([] === $authorizers) {
                throw new InvalidConfigurationException(\sprintf(
                    "'%s: push' needs a %s service, or 'topics' (here or in 'mercure: topics'): which topics a visitor may subscribe to.",
                    $this->name,
                    TopicAuthorizer::class,
                ));
            }

            // the app's LocaleSwitcher wins, contributte/translation's Translator otherwise, English alone without either.
            // Not autowired: nette-mercure would take it for a translator and localize its hubs
            $switcher = $builder->getByType(LocaleSwitcher::class);
            if (null === $switcher) {
                $builder->addDefinition($switcher = $this->prefix('localeSwitcher'))
                    ->setType(LocaleSwitcher::class)
                    ->setCreator(null === $builder->getByType(Translator::class) ? FixedLocaleSwitcher::class : ContributteLocaleSwitcher::class)
                    ->setAutowired(false);
            }

            foreach (['sender', 'subscribeAction'] as $service) {
                $definition = $builder->getDefinition($this->prefix($service));
                \assert($definition instanceof ServiceDefinition);
                $definition->setArgument('locales', new Reference($switcher));
            }

            $routes[ltrim($config->push->subscribeAtPath, '/')] = 'subscribeAction';
        }

        // before the app's routes: a catch-all "<presenter>/<action>" would take them.
        // shortcut: needs a RouteList router (any app with routes); Nette's fallback SimpleRouter has no prepend()
        $router = $builder->getDefinitionByType(Router::class);
        \assert($router instanceof ServiceDefinition);

        foreach ($routes as $mask => $action) {
            // "?->prepend()": the definition may be typed as the Router interface, which lacks prepend()
            $router->addSetup('?->prepend(?)', [
                '@self',
                new Statement(Route::class, [$mask, [
                    'presenter' => 'Nette:Micro',
                    'callback' => new Reference($this->prefix($action)),
                ]]),
            ]);
        }

        $this->registerPanel($config);

        if ($builder->hasDefinition('latte.latteFactory')) {
            $latte = $builder->getDefinition('latte.latteFactory');
            \assert($latte instanceof FactoryDefinition);
            $latte->getResultDefinition()
                ->addSetup('addExtension', [
                    new Statement(PWALatteExtension::class, [
                        'manifest' => $this->manifest(),
                    ] + (null === $config->push ? [] : [
                        'vapidPublicKey' => $config->push->vapid->publicKey,
                        'subscribePath' => $config->push->subscribeAtPath,
                    ])),
                ]);
        }
    }

    /**
     * PWA Tracy panel; the push log only exists with it, PushSender records nothing otherwise
     */
    private function registerPanel(\stdClass $config): void
    {
        $builder = $this->getContainerBuilder();
        $enabled = $config->debugger ?? ! empty($builder->parameters['debugMode']);
        if (! $enabled || ! $builder->hasDefinition('tracy.bar')) { // tracy.bar: Tracy installed and registered
            return;
        }

        $builder->addDefinition($this->prefix('manifestInspector'))
            ->setCreator(ManifestInspector::class, [
                'manifest' => $this->manifest(),
                'wwwDir' => $builder->parameters['wwwDir'] ?? null,
            ])
            ->setAutowired(false);

        $push = null;
        if (null !== $config->push) {
            $builder->addDefinition($this->prefix('sendLogger'))
                ->setCreator(SendLogger::class)
                ->setAutowired(false);
            $sender = $builder->getDefinition($this->prefix('sender'));
            \assert($sender instanceof ServiceDefinition);
            $sender->setArguments([
                'logger' => new Reference($this->prefix('sendLogger')),
            ]);

            $push = [
                'publicKey' => $config->push->vapid->publicKey,
                'subject' => $config->push->vapid->subject,
                'pushServices' => $config->push->pushServices,
                'subscribePath' => $config->push->subscribeAtPath,
            ];
        }

        $bar = $builder->getDefinition('tracy.bar');
        \assert($bar instanceof ServiceDefinition);
        $bar->addSetup('addPanel', [
            new Statement(PWAPanel::class, [
                'inspector' => new Reference($this->prefix('manifestInspector')),
                'serviceWorker' => $config->serviceWorker,
                'customServiceWorker' => $config->serviceWorker !== $this->packageServiceWorker(),
                'push' => $push,
                'logger' => null === $push ? null : new Reference($this->prefix('sendLogger')),
            ]),
            'pwa',
        ]);
    }

    /**
     * the provider's Manifest: compiled into the container once, shared
     */
    private function manifest(): Statement
    {
        return new Statement([new Reference($this->prefix('manifest')), '$manifest']);
    }

    private function packageServiceWorker(): string
    {
        return \dirname(__DIR__, 3) . '/assets/sw.js';
    }
}
