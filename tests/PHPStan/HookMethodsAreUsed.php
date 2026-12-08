<?php

declare(strict_types=1);

namespace Tests\Raneomik\NettePWA\PHPStan;

use Nette\DI\Attributes\Hook;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Methods\AlwaysUsedMethodExtension;

/**
 * nette/di calls #[Hook] methods itself, even private ones; phpstan-nette does not know it yet
 */
final class HookMethodsAreUsed implements AlwaysUsedMethodExtension
{
    public function isAlwaysUsed(MethodReflection $method): bool
    {
        return [] !== $method->getDeclaringClass()->getNativeReflection()
            ->getMethod($method->getName())
            ->getAttributes(Hook::class);
    }
}
