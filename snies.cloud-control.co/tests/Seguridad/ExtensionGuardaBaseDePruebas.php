<?php

declare(strict_types=1);

namespace Tests\Seguridad;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * SEC-01: capa 4 de GuardaBaseDePruebas. Repite la verificación:
 *  - al iniciar cada suite/clase (antes de setUpBeforeClass),
 *  - al iniciar la preparación de cada prueba (antes de setUp),
 *  - al terminar cada prueba (detecta cambios de entorno/conexión hechos
 *    por la propia prueba antes de que la siguiente escriba).
 * Ante cualquier violación detiene el proceso de inmediato.
 */
final class ExtensionGuardaBaseDePruebas implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new GuardaAlIniciarSuite(),
            new GuardaAntesDePreparar(),
            new GuardaAlTerminarPrueba(),
        );
    }

    public static function verificar(string $momento): void
    {
        $violaciones = GuardaBaseDePruebas::violacionesEnEjecucion();

        if ($violaciones !== []) {
            GuardaBaseDePruebas::detener($violaciones, $momento);
        }
    }
}

final class GuardaAlIniciarSuite implements StartedSubscriber
{
    public function notify(Started $event): void
    {
        ExtensionGuardaBaseDePruebas::verificar('inicio de ' . $event->testSuite()->name());
    }
}

final class GuardaAntesDePreparar implements PreparationStartedSubscriber
{
    public function notify(PreparationStarted $event): void
    {
        ExtensionGuardaBaseDePruebas::verificar('antes de preparar ' . $event->test()->id());
    }
}

final class GuardaAlTerminarPrueba implements FinishedSubscriber
{
    public function notify(Finished $event): void
    {
        ExtensionGuardaBaseDePruebas::verificar('al terminar ' . $event->test()->id());
    }
}
