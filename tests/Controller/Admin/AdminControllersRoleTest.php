<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Chaque contrôleur de l'administration déclare lui-même son rôle. Les attributs PHP ne s'héritent pas, et Symfony ne lit
 * que ceux de la classe concrète : un #[IsGranted] posé sur la classe parente ne protégeait aucun écran. Ce test fait
 * échouer la CI dès qu'un contrôleur l'oublie, en plus de la règle access_control de security.yaml.
 */
final class AdminControllersRoleTest extends TestCase
{
    private const array ROLES = ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];

    /** @return iterable<string, array{class-string}> */
    public static function adminControllers(): iterable
    {
        foreach (glob(\dirname(__DIR__, 3).'/src/Controller/Admin/*.php') ?: [] as $file) {
            $class = 'App\\Controller\\Admin\\'.basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);
            $isController = $reflection->isSubclassOf(AbstractCrudController::class) || $reflection->isSubclassOf(AbstractDashboardController::class);
            if ($isController && !$reflection->isAbstract()) {
                yield $reflection->getShortName() => [$class];
            }
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('adminControllers')]
    public function testAdminControllerDeclaresItsOwnRole(string $class): void
    {
        $attributes = new \ReflectionClass($class)->getAttributes(IsGranted::class);

        self::assertNotEmpty($attributes, $class.' doit porter son propre #[IsGranted].');
        $role = $attributes[0]->getArguments()[0] ?? $attributes[0]->getArguments()['attribute'] ?? null;
        self::assertContains($role, self::ROLES, $class.' doit exiger ROLE_ADMIN ou ROLE_SUPER_ADMIN.');
    }

    public function testEveryAdminControllerIsChecked(): void
    {
        // Garde-fou du test lui-même : la recherche des contrôleurs trouve bien les écrans de l'administration
        self::assertGreaterThanOrEqual(11, iterator_count(self::adminControllers()));
    }
}
