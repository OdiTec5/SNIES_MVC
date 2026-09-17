<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Consultas de solo lectura que agregan modulos + plantillas + su
 * versión activa (si existe), para las pantallas de catálogo
 * (administrativa y de usuario). No modifica datos — la creación/edición
 * de módulos, plantillas y versiones sigue viviendo en sus controladores
 * existentes (Fase 4); este servicio solo los presenta agrupados.
 */
class PlantillaCatalogoService
{
    /**
     * @return list<array<string,mixed>> Módulos con su lista de plantillas
     *         anidada (clave 'plantillas') y contadores agregados.
     */
    public function modulosConPlantillas(bool $soloActivos): array
    {
        $pdo = Database::getConnection();

        $condModulos = $soloActivos ? 'WHERE m.activo = 1' : '';
        $modulos = $pdo->query(
            "SELECT m.id, m.nombre, m.slug, m.descripcion, m.icono, m.orden, m.activo
             FROM modulos m
             {$condModulos}
             ORDER BY m.orden ASC, m.nombre ASC"
        )->fetchAll();

        $condPlantillas = $soloActivos ? 'WHERE p.activa = 1 AND m.activo = 1' : '';
        $plantillas = $pdo->query(
            "SELECT p.id, p.modulo_id, p.nombre, p.slug, p.descripcion, p.activa,
                    v.id AS version_activa_id, v.version AS version_activa,
                    v.fecha_publicacion, v.nombre_archivo_original, v.tamano_bytes,
                    (SELECT COUNT(*) FROM plantilla_versiones pv2 WHERE pv2.plantilla_id = p.id) AS total_versiones
             FROM plantillas p
             INNER JOIN modulos m ON m.id = p.modulo_id
             LEFT JOIN plantilla_versiones v ON v.plantilla_id = p.id AND v.activa = 1
             {$condPlantillas}
             ORDER BY p.nombre ASC"
        )->fetchAll();

        $porModulo = [];

        foreach ($plantillas as $plantilla) {
            $porModulo[(int) $plantilla['modulo_id']][] = $plantilla;
        }

        foreach ($modulos as &$modulo) {
            $listaPlantillas = $porModulo[(int) $modulo['id']] ?? [];
            $cargadas = 0;

            foreach ($listaPlantillas as $plantilla) {
                if ($plantilla['version_activa_id'] !== null) {
                    $cargadas++;
                }
            }

            $modulo['plantillas'] = $listaPlantillas;
            $modulo['total_plantillas'] = count($listaPlantillas);
            $modulo['plantillas_cargadas'] = $cargadas;
            $modulo['plantillas_pendientes'] = count($listaPlantillas) - $cargadas;
        }
        unset($modulo);

        return $modulos;
    }

    /**
     * Métricas globales reales para el dashboard — nunca valores fijos.
     *
     * @return array{total_modulos_activos:int,total_plantillas:int,plantillas_con_version_activa:int,plantillas_pendientes:int}
     */
    public function estadisticasGlobales(): array
    {
        $pdo = Database::getConnection();

        $totalModulosActivos = (int) $pdo->query('SELECT COUNT(*) FROM modulos WHERE activo = 1')->fetchColumn();
        $totalPlantillas = (int) $pdo->query('SELECT COUNT(*) FROM plantillas')->fetchColumn();
        $conVersionActiva = (int) $pdo->query(
            'SELECT COUNT(DISTINCT p.id)
             FROM plantillas p
             INNER JOIN plantilla_versiones v ON v.plantilla_id = p.id AND v.activa = 1'
        )->fetchColumn();

        return [
            'total_modulos_activos' => $totalModulosActivos,
            'total_plantillas' => $totalPlantillas,
            'plantillas_con_version_activa' => $conVersionActiva,
            'plantillas_pendientes' => $totalPlantillas - $conVersionActiva,
        ];
    }
}
