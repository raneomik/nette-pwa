<?php

declare(strict_types=1);

namespace Tests\Raneomik\NettePWA\Fixtures;

use Nette\DI\CompilerExtension;

/**
 * Registers a TopicAuthorizer in loadConfiguration(), as nette-mercure's 'topics' option does
 */
final class TopicsExtension extends CompilerExtension
{
    public function loadConfiguration(): void
    {
        $this->getContainerBuilder()->addDefinition($this->prefix('authorizer'))
            ->setCreator(PrefixAuthorizer::class);
    }
}
