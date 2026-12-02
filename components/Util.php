<?php
namespace app\components;

use app\widgets\JustificacionCard;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Yii;

class Util {
  public static function getProyectos(): array {
    return Yii::$app->params['proyectos'] ?? [];
  }

  public static function getProyectoById(string $tecnologicoId): ?array {
    foreach (self::getProyectos() as $proyecto) {
      if (($proyecto['id'] ?? null) === $tecnologicoId) {
        return $proyecto;
      }
    }
    return null;
  }

  public static function getDispositivosStatusTecnologico(string $tecnologicoId, $onlyDisconnected = null): array {
    $proyecto = self::getProyectoById($tecnologicoId);
    if (!$proyecto) {
      return ['errorMessage' => 'No existe un tecnológico con el id proporcionado.', 'httpCode' => 404];
    }
    if (empty($proyecto['url'])) {
      return ['errorMessage' => 'El tecnológico no tiene configurada la URL del endpoint.', 'httpCode' => 500];
    }

    $query = [];
    if ($onlyDisconnected !== null && $onlyDisconnected !== '') {
      $query['onlyDisconnected'] = $onlyDisconnected;
    }

    $url = 'https://controldeasistenciastec.com/' . $proyecto['url'] . '/web/api/dispositivos/status';
    $client = new Client([
      'timeout' => 20,
      'connect_timeout' => 10,
      'http_errors' => false,
    ]);

    try {
      $response = $client->request('GET', $url, ['query' => $query]);
      $statusCode = $response->getStatusCode();
      $body = (string)$response->getBody();
      $decoded = json_decode($body, true);

      return [
        'httpCode' => $statusCode,
        'body' => $body,
        'json' => json_last_error() === JSON_ERROR_NONE ? $decoded : null,
      ];
    } catch (GuzzleException $ex) {
      return ['errorMessage' => $ex->getMessage(), 'httpCode' => 502];
    }
  }

  public static function getReporteDispositivosDesconectados(): array {
    $tecnologicos = [];
    $errores = [];

    foreach (self::getProyectos() as $proyecto) {
      $tecnologicoId = (string)($proyecto['id'] ?? '');
      if ($tecnologicoId === '') {
        $errores[] = [
          'institucionNombre' => $proyecto['nombre'] ?? 'N/D',
          'tecnologicoId' => null,
          'errorMessage' => 'El tecnológico no tiene configurado el campo "id" en params.',
        ];
        continue;
      }

      $response = self::getDispositivosStatusTecnologico($tecnologicoId, 1);
      if (isset($response['errorMessage'])) {
        $errores[] = [
          'institucionNombre' => $proyecto['nombre'] ?? 'N/D',
          'tecnologicoId' => $tecnologicoId,
          'errorMessage' => $response['errorMessage'],
        ];
        continue;
      }

      $statusCode = (int)($response['httpCode'] ?? 500);
      if ($statusCode >= 400) {
        $errores[] = [
          'institucionNombre' => $proyecto['nombre'] ?? 'N/D',
          'tecnologicoId' => $tecnologicoId,
          'errorMessage' => 'El endpoint del tecnológico respondió con HTTP ' . $statusCode . '.',
        ];
        continue;
      }

      if (!is_array($response['json'] ?? null)) {
        $errores[] = [
          'institucionNombre' => $proyecto['nombre'] ?? 'N/D',
          'tecnologicoId' => $tecnologicoId,
          'errorMessage' => 'La respuesta del tecnológico no es JSON válido.',
        ];
        continue;
      }

      $dispositivos = self::extraerDispositivos($response['json']);
      $dispositivosDesconectados = array_values(array_filter($dispositivos, function ($dispositivo): bool {
        if (!is_array($dispositivo)) {
          return false;
        }
        return self::esDispositivoDesconectado($dispositivo);
      }));

      if (!$dispositivosDesconectados) {
        continue;
      }

      $tecnologicos[] = [
        'tecnologicoId' => $tecnologicoId,
        'institucionNombre' => $proyecto['nombre'] ?? '',
        'baseDatosNombre' => $proyecto['schema'] ?? '',
        'url' => $proyecto['url'] ?? '',
        'totalDesconectados' => count($dispositivosDesconectados),
        'dispositivosDesconectados' => array_map(function (array $dispositivo): array {
          return [
            'nombre' => self::obtenerNombreDispositivo($dispositivo),
            'info' => $dispositivo,
          ];
        }, $dispositivosDesconectados),
      ];
    }

    usort($tecnologicos, function ($a, $b) {
      return strcmp((string)$a['institucionNombre'], (string)$b['institucionNombre']);
    });

    return [
      'tecnologicos' => $tecnologicos,
      'errores' => $errores,
    ];
  }

  private static function extraerDispositivos(array $payload): array {
    $candidatos = ['dispositivos', 'devices', 'data', 'items', 'resultados', 'results'];
    foreach ($candidatos as $key) {
      if (isset($payload[$key]) && is_array($payload[$key])) {
        $lista = self::normalizarListaDispositivos($payload[$key]);
        if ($lista) {
          return $lista;
        }
      }
    }

    $directa = self::normalizarListaDispositivos($payload);
    if ($directa) {
      return $directa;
    }
    if (self::pareceDispositivo($payload)) {
      return [$payload];
    }

    foreach ($payload as $value) {
      if (is_array($value)) {
        $lista = self::extraerDispositivos($value);
        if ($lista) {
          return $lista;
        }
      }
    }

    return [];
  }

  private static function pareceDispositivo(array $value): bool {
    $keys = ['id', 'nombre', 'name', 'ip', 'status', 'estado', 'connected', 'online'];
    foreach ($keys as $key) {
      if (array_key_exists($key, $value)) {
        return true;
      }
    }
    return false;
  }

  private static function normalizarListaDispositivos(array $value): array {
    if (!self::isArrayList($value)) {
      return [];
    }
    foreach ($value as $item) {
      if (!is_array($item)) {
        return [];
      }
    }
    return $value;
  }

  private static function isArrayList(array $value): bool {
    if ($value === []) {
      return true;
    }
    return array_keys($value) === range(0, count($value) - 1);
  }

  private static function esDispositivoDesconectado(array $dispositivo): bool {
    $flags = ['connected', 'isConnected', 'online', 'isOnline', 'activo', 'isActive'];
    foreach ($flags as $key) {
      if (array_key_exists($key, $dispositivo)) {
        return !filter_var($dispositivo[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
      }
    }

    $statusKeys = ['estado', 'status', 'connection_status', 'conexion'];
    foreach ($statusKeys as $key) {
      if (!array_key_exists($key, $dispositivo)) {
        continue;
      }
      $valor = strtolower(trim((string)$dispositivo[$key]));
      if ($valor === '' || $valor === '1' || $valor === 'true' || $valor === 'conectado' || $valor === 'online') {
        return false;
      }
      if ($valor === '0' || $valor === 'false' || strpos($valor, 'desconect') !== false || strpos($valor, 'offline') !== false) {
        return true;
      }
    }

    // Cuando el endpoint remoto recibe onlyDisconnected=1 suele devolver ya filtrado.
    return true;
  }

  private static function obtenerNombreDispositivo(array $dispositivo): string {
    $keys = ['nombre', 'name', 'device_name', 'dispositivo', 'alias', 'modelo', 'id'];
    foreach ($keys as $key) {
      if (isset($dispositivo[$key]) && trim((string)$dispositivo[$key]) !== '') {
        return trim((string)$dispositivo[$key]);
      }
    }
    return 'Dispositivo sin nombre';
  }

  /** Incidencias sin justificar, agrupadas por persona; consultas directas al schema del proyecto. */
  public static function getIncidenciasTecnologico(string $tecnologicoId, string $fecha): array {
    return self::getIncidenciasPeriodo($tecnologicoId, $fecha, $fecha, false);
  }

  public static function getResumenIncidenciasTecnologico(string $tecnologicoId, string $fechaInicio, ?string $fechaFin = null): array {
    return self::getIncidenciasPeriodo($tecnologicoId, $fechaInicio, $fechaFin ?: $fechaInicio, true);
  }

  private static function getIncidenciasPeriodo(string $tecnologicoId, string $fechaInicio, string $fechaFin, bool $incluirNotasMalas): array {
    $proyecto = self::getProyectoById($tecnologicoId);
    if (!$proyecto) {
      return ['errorMessage' => 'No existe un tecnológico con el id proporcionado.', 'httpCode' => 404];
    }
    foreach ([$fechaInicio, $fechaFin] as $fecha) {
      $dia = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
      if (!$dia || $dia->format('Y-m-d') !== $fecha) {
        return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.', 'httpCode' => 400];
      }
    }
    if ($fechaInicio > $fechaFin) {
      return ['errorMessage' => 'fecha_inicio no puede ser mayor que fecha_fin.', 'httpCode' => 400];
    }

    $db = Yii::$app->db;
    $schema = $db->quoteTableName($proyecto['schema']);
    $params = [':fechaInicio' => $fechaInicio, ':fechaFin' => $fechaFin];
    $tablaJustificacion = self::getTablaAsistenciaJustificacion($db, $proyecto['schema']);
    $filtroJustificacion = '';
    if ($tablaJustificacion) {
      $tablaJustificacion = $db->quoteTableName($tablaJustificacion);
      // Mismo criterio del dashboard: justifica=4 para falta y justifica=1 para retardo.
      $filtroJustificacion = "AND NOT EXISTS (
        SELECT 1 FROM {$schema}.{$tablaJustificacion} AS aj
        INNER JOIN {$schema}.justificaciones AS j ON j.id = aj.justificacion_id
        WHERE aj.asistencia_id = a.id AND j.status = 1
          AND j.justifica = CASE WHEN a.incidencia = 3 THEN 4 ELSE 1 END
      )";
    }

    $filtroIncidencias = 'a.status_proceso = 2 AND a.incidencia IN (1, 2, 10) AND a.tipo_retardo IN (2, 3)';
    if (!$incluirNotasMalas) {
      // El endpoint diario también incluye faltas, aun si el proceso está pendiente.
      $filtroIncidencias = "a.incidencia = 3 OR ({$filtroIncidencias})";
    }
    $filas = $db->createCommand("
      SELECT p.id AS personal_id, p.nombre, p.apellido_paterno, p.apellido_materno,
        p.numero_empleado, d.nombre AS departamento, p.telefono, p.correo_institucional,
        a.fecha, a.incidencia, a.tipo_retardo
      FROM {$schema}.asistencias AS a
      INNER JOIN {$schema}.personal AS p ON p.id = a.personal_id
      LEFT JOIN {$schema}.departamentos AS d ON d.id = p.departamento_id
      WHERE a.fecha BETWEEN :fechaInicio AND :fechaFin AND a.status = 1 AND a.fecha_eliminacion IS NULL
        AND ({$filtroIncidencias})
        {$filtroJustificacion}
      ORDER BY p.nombre, p.apellido_paterno, p.apellido_materno, p.id, a.fecha
    ", $params)->queryAll();

    $conteosVacios = [
      'retardosMenores' => 0, 'retardosMayores' => 0,
    ];
    if ($incluirNotasMalas) {
      $conteosVacios['notasMalas'] = 0;
    } else {
      $conteosVacios['faltas'] = 0;
    }
    $resumen = array_merge($conteosVacios, ['totalPersonal' => 0]);
    $personal = [];
    foreach ($filas as $fila) {
      $id = (int)$fila['personal_id'];
      if (!isset($personal[$id])) {
        $nombre = implode(' ', array_filter(array_map('trim', [
          (string)$fila['nombre'], (string)$fila['apellido_paterno'], (string)$fila['apellido_materno'],
        ]), static function ($parte) { return $parte !== ''; }));
        $personal[$id] = [
          'personalId' => $id,
          'nombre' => $nombre,
          'numeroEmpleado' => (string)$fila['numero_empleado'],
          'departamento' => $fila['departamento'],
          'telefono' => trim((string)$fila['telefono']) ?: null,
          'correo' => trim((string)$fila['correo_institucional']) ?: null,
          'incidencias' => $conteosVacios,
        ];
        if ($incluirNotasMalas) {
          $personal[$id]['dias'] = [];
        }
      }
      $esFalta = (int)$fila['incidencia'] === 3;
      $esMenor = (int)$fila['tipo_retardo'] === 2;
      $contador = $esFalta ? 'faltas' : ($esMenor ? 'retardosMenores' : 'retardosMayores');
      $personal[$id]['incidencias'][$contador]++;
      if ($incluirNotasMalas) {
        $fechaDia = (string)$fila['fecha'];
        if (!isset($personal[$id]['dias'][$fechaDia])) {
          $personal[$id]['dias'][$fechaDia] = ['fecha' => $fechaDia, 'resumen' => $conteosVacios];
        }
        $personal[$id]['dias'][$fechaDia]['resumen'][$contador]++;
      }
    }
    if ($incluirNotasMalas) {
      foreach ($personal as $id => &$persona) {
        // La conversión se realiza por persona sobre todo el rango, nunca sobre el total global.
        $persona['incidencias']['notasMalas'] = intdiv($persona['incidencias']['retardosMenores'], 2)
          + $persona['incidencias']['retardosMayores'];
        if ($persona['incidencias']['notasMalas'] === 0) {
          unset($personal[$id]);
          continue;
        }
        foreach ($persona['dias'] as &$dia) {
          $dia['resumen']['notasMalas'] = intdiv($dia['resumen']['retardosMenores'], 2)
            + $dia['resumen']['retardosMayores'];
        }
        unset($dia);
        $persona['dias'] = array_values($persona['dias']);
      }
      unset($persona);
    }
    foreach ($personal as $persona) {
      foreach ($persona['incidencias'] as $tipo => $cantidad) {
        $resumen[$tipo] += $cantidad;
      }
    }
    $resumen['totalPersonal'] = count($personal);

    $resultado = [
      'tecnologicoId' => $tecnologicoId,
      'institucionNombre' => $proyecto['nombre'],
    ];
    if ($incluirNotasMalas) {
      $resultado['fecha_inicio'] = $fechaInicio;
      $resultado['fecha_fin'] = $fechaFin;
    } else {
      $resultado['fecha'] = $fechaInicio;
    }
    return array_merge($resultado, [
      'personal' => array_values($personal),
      'resumen' => $resumen,
    ]);
  }

  public static function getResumenTecnologico(string $tecnologicoId, $fechaInicio = null, $fechaFin = null): array {
    $proyecto = self::getProyectoById($tecnologicoId);
    if (!$proyecto) {
      return ['errorMessage' => 'No existe un tecnológico con el id proporcionado.'];
    }

    if (!$fechaInicio) {
      $fechaInicio = date('Y-m-d');
    }
    if (!$fechaFin) {
      $fechaFin = $fechaInicio;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaInicio) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaFin)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }
    if (strtotime($fechaInicio) > strtotime($fechaFin)) {
      return ['errorMessage' => 'El rango de fechas no es válido. fecha_inicio no puede ser mayor que fecha_fin.'];
    }

    $schema = $proyecto['schema'];
    $db = Yii::$app->db;

    $acumuladoAsistencias = [
      'total' => 0,
      'pendientes' => 0,
      'iniciadas' => 0,
      'correctas' => 0,
      'conIncidencia' => 0,
      'cantidadRegistrosBiometricosDia' => 0,
    ];
    $acumuladoPersonal = [
      'cantidadPersonalDia' => 0,
      'faltas' => 0,
      'sin_faltas' => 0,
      'retardos_mayores' => 0,
      'retardos_menores' => 0,
    ];
    $problemasRecuperacion = false;
    $fechasProblemasRecuperacion = [];

    $cursor = strtotime($fechaInicio);
    $fin = strtotime($fechaFin);
    while ($cursor <= $fin) {
      $fechaActual = date('Y-m-d', $cursor);

      $recuperacionesDia = self::getRecuperaciones($fechaActual);
      if (isset($recuperacionesDia['errorMessage'])) {
        return $recuperacionesDia;
      }
      $contadoresDia = self::getContadoresDashboard($fechaActual);
      if (isset($contadoresDia['errorMessage'])) {
        return $contadoresDia;
      }

      $recuperacionDia = self::findBySchema($recuperacionesDia, $schema);
      if ((int)($recuperacionDia['incompletos'] ?? 0) > 0) {
        $problemasRecuperacion = true;
        $fechasProblemasRecuperacion[] = $fechaActual;
      }

      $contadorDia = self::findBySchema($contadoresDia, $schema);
      if ($contadorDia) {
        $acumuladoAsistencias['total'] += (int)($contadorDia['total'] ?? 0);
        $acumuladoAsistencias['pendientes'] += (int)($contadorDia['pendientes'] ?? 0);
        $acumuladoAsistencias['iniciadas'] += (int)($contadorDia['iniciadas'] ?? 0);
        $acumuladoAsistencias['correctas'] += (int)($contadorDia['correctas'] ?? 0);
        $acumuladoAsistencias['conIncidencia'] += (int)($contadorDia['conIncidencia'] ?? 0);
        $acumuladoAsistencias['cantidadRegistrosBiometricosDia'] += (int)($contadorDia['cantidadRegistrosBiometricosDia'] ?? 0);

        $acumuladoPersonal['cantidadPersonalDia'] += (int)($contadorDia['cantidadPersonalDia'] ?? 0);
        $acumuladoPersonal['faltas'] += (int)($contadorDia['faltas'] ?? 0);
        $acumuladoPersonal['sin_faltas'] += (int)($contadorDia['correctos'] ?? 0);
        $acumuladoPersonal['retardos_mayores'] += (int)($contadorDia['retardos_mayores'] ?? 0);
        $acumuladoPersonal['retardos_menores'] += (int)($contadorDia['retardos_menores'] ?? 0);
      }

      $cursor = strtotime('+1 day', $cursor);
    }

    // Mantener estos bloques en la fecha final para no romper la estructura de respuesta actual.
    $recuperaciones = self::getRecuperaciones($fechaFin);
    if (isset($recuperaciones['errorMessage'])) {
      return $recuperaciones;
    }
    $asistencias = self::getAsistencias($fechaFin);
    if (isset($asistencias['errorMessage'])) {
      return $asistencias;
    }
    $justificaciones = self::getJustificaciones($fechaFin);
    if (isset($justificaciones['errorMessage'])) {
      return $justificaciones;
    }

    $recuperacion = self::findBySchema($recuperaciones, $schema);
    $asistencia = self::findBySchema($asistencias, $schema);
    $justificacion = self::findBySchema($justificaciones, $schema);

    $personalActivo = (int)$db->createCommand("SELECT COUNT(*) FROM {$schema}.personal WHERE status = :status")
      ->bindValues([
        ':status' => 1,
      ])
      ->queryScalar();

    $errores = [
      'huboProblemasRecuperacion' => $problemasRecuperacion,
    ];
    if ($problemasRecuperacion) {
      $fechasProblemasRecuperacion = array_values(array_unique($fechasProblemasRecuperacion));
      sort($fechasProblemasRecuperacion);
      $errores['fechasConProblemasRecuperacion'] = $fechasProblemasRecuperacion;
    }

    return [
      'tecnologicoId' => $proyecto['id'] ?? null,
      'institucionNombre' => $proyecto['nombre'] ?? null,
      'baseDatosNombre' => $schema,
      'url' => $proyecto['url'] ?? null,
      'fechaConsulta' => $fechaInicio === $fechaFin ? $fechaInicio : null,
      'fechaInicioConsulta' => $fechaInicio,
      'fechaFinConsulta' => $fechaFin,
      'personal_activo' => $personalActivo,
      'resumen' => [
        'asistencias' => $acumuladoAsistencias,
        'personal' => $acumuladoPersonal,
        'errores' => $errores,
      ],
      'recuperaciones' => $recuperacion,
      'justificaciones' => $justificacion,
      'asistencias' => $asistencia,
    ];
  }

  private static function findBySchema(array $items, string $schema): ?array {
    foreach ($items as $item) {
      if (($item['baseDatosNombre'] ?? null) === $schema) {
        return $item;
      }
    }
    return null;
  }

  public static function getRecuperacionesBackup($fecha = null) {
    if (!$fecha) {
      $fecha = date('Y-m-d');
    }
    // validar que la fecha tenga el formato correcto
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }
    try {
      $db = Yii::$app->db; // O Yii::$app->otraDb si es una conexión externa

      // 1. Definir variables y configurar la sesión
      $db->createCommand("SET @fecha_recuperacion = '{$fecha}';")->execute();
      $db->createCommand("SET SESSION group_concat_max_len = 1000000;")->execute();

      $proyectos = self::getProyectos();

      // 2. Construir el SQL dinámico en la variable @sql_completo
      $sqlConstruccion = "
      SELECT GROUP_CONCAT(
          CONCAT('SELECT
              ''', 
              CASE schema_name  
      ";

      foreach ($proyectos as $proyecto) {
        $sqlConstruccion .= "WHEN '{$proyecto['schema']}' THEN '{$proyecto['nombre']}'";
      }

      $sqlConstruccion .= "
                ELSE schema_name 
              END, 
              ''' AS Institucion,
              ''', schema_name, ''' AS BD,
              bp.fecha AS Fecha,
              COUNT(bp.id) AS Cantidad_Personal,
              COALESCE(b3.incompletos, 0) AS Cantidad_Personal_Recuperacion_Incompleta
          FROM ', schema_name, '.bitacora_procesamiento AS bp
          LEFT JOIN (
              SELECT fecha, COUNT(*) AS incompletos
              FROM ', schema_name, '.bitacora_procesamiento
              WHERE todos_registros_asistencia_obtenidos = 0 
                AND status = 1 
                AND fecha = ''', @fecha_recuperacion, '''
              GROUP BY fecha
          ) AS b3 ON b3.fecha = bp.fecha
          WHERE bp.fecha = ''', @fecha_recuperacion, ''' AND bp.status = 1
          GROUP BY bp.fecha')
          SEPARATOR ' UNION ALL '
      ) INTO @sql_completo
      FROM information_schema.schemata
      WHERE schema_name IN (
      ";

      $temp = [];
      foreach ($proyectos as $proyecto) {
        $temp[]= "'{$proyecto['schema']}'";
      }
      $sqlConstruccion .= implode(', ', $temp);

      $sqlConstruccion .= ");";

      $db->createCommand($sqlConstruccion)->execute();

      // 3. Preparar, ejecutar y recuperar los resultados del UNION ALL
      $db->createCommand("PREPARE stmt FROM @sql_completo;")->execute();

      // Aquí es donde realmente obtenemos el array de datos final
      $resultados = $db->createCommand("EXECUTE stmt;")->queryAll();

      // Limpieza
      $db->createCommand("DEALLOCATE PREPARE stmt;")->execute();

      // devolver un array con el resultado
      return $resultados;
    } catch (\Exception $ex) {
      return ['errorMessage' => $ex->getMessage()];
    }
  }

  public static function getRecuperaciones($fecha = null): array {
    if (!$fecha) {
      $fecha = date('Y-m-d');
    }
    // validar que la fecha tenga el formato correcto
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }
    $select = [
      'inicio_ejecucion',
      'fin_ejecucion',
      'tiempo_transcurrido',
      'fecha_inicio_a_procesar',
      'fecha_fin_a_procesar',
      'total_personal',
      'observaciones',
      'numero_errores',
      'resumen',
    ];
    $select = implode(', ', $select);
    try {
      $db = Yii::$app->db;
      $resultados = [];
      foreach (self::getProyectos() as $proyecto) {
        $resultado = [
          'institucionNombre' => $proyecto['nombre'],
          'baseDatosNombre' => $proyecto['schema'],
          'fecha' => null,
          'totalEmpleados' => 0,
          'analizados' => 0,
          'recuperados' => 0,
          'incompletos' => 0,
          'inicioEjecucion' => null,
          'finEjecucion' => null,
          'tiempoTranscurrido' => null,
          'fechaInicioAProcesar' => null,
          'fechaFinAProcesar' => null,
          'numeroErrores' => 0,
          'encontrado' => false,
        ];
        $data = $db->createCommand("SELECT {$select} FROM {$proyecto['schema']}.procesos_background WHERE tipo_proceso = :tipo_proceso AND DATE(inicio_ejecucion) = :fecha LIMIT 1")
          ->bindValues([
            ':tipo_proceso' => 1,
            ':fecha' => $fecha,
          ])
          ->queryOne();
        if (!$data) {
          // intentar buscar el último registro de recuperación antes de la fecha dada
          $data = $db->createCommand("SELECT {$select} FROM {$proyecto['schema']}.procesos_background WHERE tipo_proceso = :tipo_proceso AND DATE(inicio_ejecucion) < :fecha ORDER BY fecha_inicio_a_procesar DESC LIMIT 1")
            ->bindValues([
              ':tipo_proceso' => 1,
              ':fecha' => $fecha,
            ])
            ->queryOne();
        }
        if ($data) {
          $resumen = json_decode($data['resumen'], true);
          $resumen = is_array($resumen) ? $resumen : [];
          $observaciones = json_decode($data['observaciones'], true);
          $observaciones = is_array($observaciones) ? $observaciones : [];

          $resultado['fecha'] = date('Y-m-d', strtotime($data['inicio_ejecucion']));
          $resultado['totalEmpleados'] = $data['total_personal'];
          $resultado['totalARecuperar'] = $resumen['total_personal'] ?? 0;
          $resultado['recuperados'] = $resumen['recuperados'] ?? 0;
          $resultado['incompletos'] = $resumen['incompletos'] ?? 0;
          $resultado['asistenciasProcesadas'] = $observaciones['asistenciasProcesadas'] ?? 0;
          $resultado['asistenciasTotalesAnalizadas'] = $observaciones['asistenciasTotalesAnalizadas'] ?? 0;
          $resultado['inicioEjecucion'] = $data['inicio_ejecucion'];
          $resultado['finEjecucion'] = $data['fin_ejecucion'];
          $resultado['tiempoTranscurrido'] = $data['tiempo_transcurrido'];
          $resultado['fechaInicioAProcesar'] = $data['fecha_inicio_a_procesar'];
          $resultado['fechaFinAProcesar'] = $data['fecha_fin_a_procesar'];
          $resultado['fechaHoraActualizacion'] = $resumen['detalles_actualizacion']['fecha_hora_actualizacion'] ?? null;
          $resultado['numeroErrores'] = $data['numero_errores'];
          $resultado['encontrado'] = true;
          $resultado['sinConexion'] = $resumen['detalles_actualizacion']['sin_conexion'] ?? false;
        }
        $resultados[] = $resultado;
      }
      // ordenar el multiarray por fecha_inicio_a_procesar ascendente, si no existe
      usort($resultados, function ($a, $b) {
        $fechaA = $a['inicioEjecucion'] ?? '0000-00-00';
        $fechaB = $b['inicioEjecucion'] ?? '0000-00-00';
        return strtotime($fechaA) <=> strtotime($fechaB);
        // return strtotime($b['inicioEjecucion'] ?? '1970-01-01') <=> strtotime($a['inicioEjecucion'] ?? '1970-01-01');
      });
      return $resultados;
    } catch (\Exception $ex) {
      return ['errorMessage' => $ex->getMessage()];
    }
  }

  public static function getAsistencias($fecha = null): array {
    if (!$fecha) {
      $fecha = date('Y-m-d');
    }
    // validar que la fecha tenga el formato correcto
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }
    $select = [
      'p.numero_empleado',
      'p.nombre',
      'p.apellido_paterno',
      'p.apellido_materno',
      'a.id',
      'a.hora_inicio',
      'a.hora_fin',
      'a.hora_inicio_registrada',
      'a.hora_fin_registrada',
      'a.fecha',
      'a.status_proceso',
      'a.status',
    ];
    $select = implode(', ', $select);
    try {
      $db = Yii::$app->db;
      $resultados = [];
      foreach (self::getProyectos() as $proyecto) {
        $ultimaFecha = $fecha;
        $esDeHoy = true;
        $asistenciasTotales = $totalAsistenciasHoy = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.asistencias WHERE fecha = :fecha AND status = :status")
          ->bindValues([
            ':fecha' => $fecha,
            ':status' => 1,
          ])
          ->queryScalar();
        if ($totalAsistenciasHoy <= 0) {
          $esDeHoy = false;
          $ultimaFecha = $db->createCommand("SELECT fecha FROM {$proyecto['schema']}.asistencias WHERE fecha < :fecha AND status = :status ORDER BY fecha DESC LIMIT 1")
            ->bindValues([
              ':fecha' => $fecha,
              ':status' => 1,
            ])
            ->queryScalar();
          $asistenciasTotales = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.asistencias WHERE fecha = :fecha AND status = :status")
            ->bindValues([
              ':fecha' => $ultimaFecha,
              ':status' => 1,
            ])
            ->queryScalar();
        }
        $personalTotal = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.personal WHERE status = :status")
          ->bindValues([
            ':status' => 1,
          ])
          ->queryScalar();
        $asistenciasEnProceso = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.asistencias WHERE fecha = :fecha AND status = :status AND status_proceso = :statusProceso")
          ->bindValues([
            ':fecha' => $ultimaFecha,
            ':status' => 1,
            ':statusProceso' => 1,
          ])
          ->queryScalar();
        $asistenciasCompletadas = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.asistencias WHERE fecha = :fecha AND status = :status AND status_proceso = :statusCompletado")
          ->bindValues([
            ':fecha' => $ultimaFecha,
            ':status' => 1,
            ':statusCompletado' => 2,
          ])
          ->queryScalar();
        $alertaSinChecadas = false;
        if (!$esDeHoy) {
          // falta alerta para cuando no hay checadas de la última fecha que no es hoy!
          $alertaSinChecadas = $asistenciasEnProceso <= 0 && $asistenciasCompletadas <= 0;
        }
        $resultado = [
          'institucionNombre' => $proyecto['nombre'],
          'baseDatosNombre' => $proyecto['schema'],
          'esDeHoy' => $esDeHoy,
          'personalTotal' => $personalTotal,
          'asistenciasEnProceso' => $asistenciasEnProceso,
          'asistenciasCompletadas' => $asistenciasCompletadas,
          'asistenciasTotales' => $asistenciasTotales,
          'alertaSinChecadas' => $alertaSinChecadas
        ];

        $ultimadaChecadaQuery = "
        SELECT {$select} FROM {$proyecto['schema']}.asistencias AS a 
        LEFT JOIN {$proyecto['schema']}.personal AS p ON a.personal_id = p.id 
        WHERE a.fecha § :fecha AND a.status = :status AND (a.status_proceso = :statusProceso OR a.status_proceso = :statusCompletado)
        ORDER BY
            CASE WHEN a.status_proceso = 1 THEN a.hora_inicio_registrada END DESC,
            CASE WHEN a.status_proceso = 2 THEN a.hora_fin_registrada END DESC
        LIMIT 1
        ";
        $params = [
          ':fecha' => $ultimaFecha,
          ':status' => 1,
          ':statusProceso' => 1,
          ':statusCompletado' => 2,
        ];
        $ultimaChecada = $db->createCommand(str_replace('§', '=', $ultimadaChecadaQuery))->bindValues($params)->queryOne();
        if (!$ultimaChecada) {
          $ultimaChecada = $db->createCommand(str_replace('§', '<', $ultimadaChecadaQuery))->bindValues($params)->queryOne();
        }
        if ($ultimaChecada) {
          $resultado = array_merge($resultado, $ultimaChecada);
          $resultado['fechaUltimaChecada'] = $ultimaChecada['fecha'];
        }
        $resultados[] = $resultado;
      }
      usort($resultados, function ($a, $b) {
        $nombreA = $a['institucionNombre'];
        $nombreB = $b['institucionNombre'];
        return strtotime($nombreA) <=> strtotime($nombreB);
      });
      return $resultados;
    } catch (\Exception $ex) {
      return ['errorMessage' => $ex->getMessage()];
    }
  }

  public static function getJustificaciones($fecha = null): array {
    if (!$fecha) {
      $fecha = date('Y-m-d');
    }
    // validar que la fecha tenga el formato correcto
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }
    $select = [
      'j.tipo',
      'j.justifica',
      'm.nombre AS motivo',
      'j.vacacion_id',
      'j.fecha_inicio',
      'j.hora_inicio',
      'j.fecha_fin',
      'j.hora_fin',
      'j.observaciones',
//      'creado_por',
      'j.fecha_creacion',
      'j.hora_creacion',
    ];
    $select = implode(', ', $select);
    try {
      $db = Yii::$app->db;
      $resultados = [];
      foreach (self::getProyectos() as $proyecto) {
        $ultimaFecha = $fecha;
        $esDeHoy = true;
        $justificacionesTotales = $totalJustificacionesHoy = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.justificaciones WHERE fecha_creacion = :fecha_creacion AND status = :status")
          ->bindValues([
            ':fecha_creacion' => $fecha,
            ':status' => 1,
          ])
          ->queryScalar();
        if ($totalJustificacionesHoy <= 0) {
          $esDeHoy = false;
          $ultimaFecha = $db->createCommand("SELECT fecha_creacion FROM {$proyecto['schema']}.justificaciones WHERE fecha_creacion < :fecha_creacion AND status = :status ORDER BY id DESC LIMIT 1")
            ->bindValues([
              ':fecha_creacion' => $fecha,
              ':status' => 1,
            ])
            ->queryScalar();
          $justificacionesTotales = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.justificaciones WHERE fecha_creacion = :fecha_creacion AND status = :status")
            ->bindValues([
              ':fecha_creacion' => $ultimaFecha,
              ':status' => 1,
            ])
            ->queryScalar();
        }
        $personalTotal = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.personal WHERE status = :status")
          ->bindValues([
            ':status' => 1,
          ])
          ->queryScalar();
        $totalJustificaciones = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.justificaciones WHERE fecha_creacion = :fechaCreacion AND status = :status AND justifica != :justifica")
          ->bindValues([
            ':fechaCreacion' => $ultimaFecha,
            ':status' => 1,
            ':justifica' => JustificacionCard::JUSTIFICA_PERMISO_POR_HORAS,
          ])
          ->queryScalar();
        $totalPermisos = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.justificaciones WHERE fecha_creacion = :fechaCreacion AND status = :status AND justifica = :justifica")
          ->bindValues([
            ':fechaCreacion' => $ultimaFecha,
            ':status' => 1,
            ':justifica' => JustificacionCard::JUSTIFICA_PERMISO_POR_HORAS,
          ])
          ->queryScalar();
        $sinJustificaciones = false;
        if (!$esDeHoy) {
          $sinJustificaciones = $justificacionesTotales <= 0;
        }

        $resultado = [
          'institucionNombre' => $proyecto['nombre'],
          'baseDatosNombre' => $proyecto['schema'],
          'esDeHoy' => $esDeHoy,
          'personalTotal' => $personalTotal,
          'totalJustificaciones' => $totalJustificaciones,
          'totalPermisos' => $totalPermisos,
          'sinJustificaciones' => $sinJustificaciones,
        ];
        $ultimadaJustificacionQuery = "
        SELECT {$select} FROM {$proyecto['schema']}.justificaciones as j
        LEFT JOIN {$proyecto['schema']}.motivos AS m ON j.motivo_id = m.id
        WHERE j.fecha_creacion § :fechaCreacion AND j.status = :status
        ORDER BY j.id DESC
        LIMIT 1
        ";
        $params = [
          ':fechaCreacion' => $ultimaFecha,
          ':status' => 1,
        ];
        $ultimaJustificacion = $db->createCommand(str_replace('§', '=', $ultimadaJustificacionQuery))->bindValues($params)->queryOne();
        if (!$ultimaJustificacion) {
          $ultimaJustificacion = $db->createCommand(str_replace('§', '<', $ultimadaJustificacionQuery))->bindValues($params)->queryOne();
        }
        if ($ultimaJustificacion) {
          $resultado = array_merge($resultado, $ultimaJustificacion);
          $resultado['fecha'] = $ultimaJustificacion['fecha_creacion'];
        }
        $resultados[] = $resultado;
      }
      usort($resultados, function ($a, $b) {
        $nombreA = $a['institucionNombre'];
        $nombreB = $b['institucionNombre'];
        return strtotime($nombreA) <=> strtotime($nombreB);
      });
      return $resultados;
    } catch (\Exception $ex) {
      return ['errorMessage' => $ex->getMessage()];
    }
  }

  public static array $months = [
    'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
  ];

  public static function formatDate($date, array $params = []): ?string {
    // <editor-fold defaultstate="collapsed" desc="Variables y Validacion">

    $separator = $params['separator'] ?? '/';
    $case = $params['case'] ?? 'mixed';
    $type = $params['type'] ?? 'short';
    if (!in_array($separator, ['/', '-', 'full'])) {
      $separator = '/';
    }
    if (!in_array($case, ['mixed', 'upper', 'lower'])) {
      $case = 'mixed';
    }
    if (!in_array($type, ['short', 'long'])) {
      $type = 'short';
    }
    if (!$date) {
      return null;
    }
    if (!is_string($date) && !is_int($date)) {
      return null;
    }
    if (is_string($date)) {
      if (!strtotime($date)) {
        return null;
      }
      $date = strtotime($date);
    }

    // </editor-fold>

    // <editor-fold defaultstate="collapsed" desc="Date Breakdown">

    $day = date('d', $date);
    $year = date('Y', $date);
    $month = self::$months[date('n', $date) - 1];
    if ($type === 'short') {
      $month = mb_substr($month, 0, 3);
    }
    if ($case === 'upper') {
      $month = mb_strtoupper($month);
    } else if ($case === 'lower') {
      $month = mb_strtolower($month);
    }

    // </editor-fold>

    // <editor-fold defaultstate="collapsed" desc="Formato Final">

    switch ($separator) {
      case '/':
        return "{$day}/{$month}/{$year}";
      case '-':
        return "{$day}-{$month}-{$year}";
      case 'full':
        return "{$day} de {$month} del {$year}";
      default:
        return '';
    }

    // </editor-fold>
  }

  public static function formatTime($time, array $params = []): ?string {
    // <editor-fold defaultstate="collapsed" desc="Variables y Validacion">

    $hourFormat = $params['hourFormat'] ?? 12;
    $addSeconds = $params['addSeconds'] ?? true;
    $useMeridien = $params['useMeridien'] ?? true;
    if (!in_array($hourFormat, [12, 24])) {
      $hourFormat = 12;
    }
    $addSeconds = is_bool($addSeconds) ? $addSeconds : true;
    $useMeridien = is_bool($useMeridien) ? $useMeridien : true;
    if (!$time) {
      return null;
    }
    if (!is_string($time) && !is_int($time)) {
      return null;
    }
    if (is_string($time)) {
      if (!strtotime($time)) {
        return null;
      }
      $time = strtotime($time);
    }

    // </editor-fold>

    // <editor-fold defaultstate="collapsed" desc="Time Breakdown">

    $hours = date($hourFormat === 12 ? 'h' : 'H', $time);
    $minutes = date('i', $time);
    $seconds = date('s', $time);
    $meridiem = date('a', $time);

    // </editor-fold>

    // <editor-fold defaultstate="collapsed" desc="Formato Final">

    return "{$hours}:{$minutes}" . ($addSeconds ? ":{$seconds}" : '') . ($useMeridien ? " {$meridiem}" : '');

    // </editor-fold>
  }

  public static function obtenerTiempoTranscurrido($inicio, $fin): string {
    $fechaInicio = new \DateTime($inicio);
    $fechaFin    = new \DateTime($fin);

    // 1. Calculamos los segundos totales de diferencia
    $segundosTranscurridos = $fechaFin->getTimestamp() - $fechaInicio->getTimestamp();

    if ($segundosTranscurridos <= 0) {
      return '0s';

//      return [
//        'formato_corto' => '0s',
//        'segundos' => 0
//      ];
    }

    // 2. Obtenemos el desglose del intervalo
    $diferencia = $fechaInicio->diff($fechaFin);
    $resultadoTexto = [];

    // Sumamos los días multiplicados por 24 a las horas por si pasa de un día a otro
    $horasTotales = ($diferencia->days * 24) + $diferencia->h;

    // Agregar horas si existen
    if ($horasTotales > 0) {
      $resultadoTexto[] = $horasTotales . 'h';
    }

    // Agregar minutos si existen
    if ($diferencia->i > 0) {
      $resultadoTexto[] = $diferencia->i . 'm';
    }

    // Agregar segundos si existen
    if ($diferencia->s > 0) {
      $resultadoTexto[] = $diferencia->s . 's';
    }

    return implode(' ', $resultadoTexto);

//    return [
//      'formato_corto' => implode(' ', $resultadoTexto),
//      'segundos'      => $segundosTranscurridos
//    ];
  }

  public static function getContadoresDashboard($fecha = null): array {
    if (!$fecha) {
      $fecha = date('Y-m-d');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return ['errorMessage' => 'Fecha no válida. El formato debe ser YYYY-MM-DD.'];
    }

    try {
      $db = Yii::$app->db;
      $resultados = [];
      foreach (self::getProyectos() as $proyecto) {
        $contadores = $db->createCommand("
          SELECT
            COUNT(a.id) AS total,
            SUM(CASE WHEN a.revision_incidencia = :no AND a.status_proceso NOT IN (:proceso, :completado) THEN 1 ELSE 0 END) AS pendientes,
            SUM(CASE WHEN a.revision_incidencia = :no AND a.status_proceso NOT IN (:pendiente, :completado) THEN 1 ELSE 0 END) AS iniciadas,
            SUM(CASE WHEN a.incidencia = :ninguna AND a.status_proceso = :completado THEN 1 ELSE 0 END) AS correctas,
            SUM(CASE WHEN a.incidencia != :ninguna AND a.status_proceso = :completado THEN 1 ELSE 0 END) AS con_incidencia
          FROM {$proyecto['schema']}.asistencias AS a
          WHERE a.fecha = :fecha AND a.status = :status AND a.fecha_eliminacion IS NULL
        ")
          ->bindValues([
            ':fecha' => $fecha,
            ':status' => 1,
            ':no' => 0,
            ':proceso' => 1,
            ':completado' => 2,
            ':pendiente' => 0,
            ':ninguna' => 0,
          ])
          ->queryOne();

        $cantidadRegistrosBiometricosDia = $db->createCommand("SELECT COUNT(*) FROM {$proyecto['schema']}.checador_log WHERE fecha_checador = :fecha AND status = :status")
          ->bindValues([
            ':fecha' => $fecha,
            ':status' => 1,
          ])
          ->queryScalar();

        $cantidadPersonalDia = $db->createCommand("SELECT COUNT(DISTINCT a.personal_id) FROM {$proyecto['schema']}.asistencias AS a WHERE a.fecha = :fecha AND a.status = :status AND a.fecha_eliminacion IS NULL")
          ->bindValues([
            ':fecha' => $fecha,
            ':status' => 1,
          ])
          ->queryScalar();
        $tablaAsistenciaJustificacion = self::getTablaAsistenciaJustificacion($db, $proyecto['schema']);
        $filtroFaltaNoJustificada = '';
        $filtroRetardoNoJustificado = '';
        if ($tablaAsistenciaJustificacion) {
          $filtroFaltaNoJustificada = "
                  AND NOT EXISTS (
                    SELECT 1
                    FROM {$proyecto['schema']}.{$tablaAsistenciaJustificacion} AS aj
                    INNER JOIN {$proyecto['schema']}.justificaciones AS j ON j.id = aj.justificacion_id
                    WHERE aj.asistencia_id = a.id
                      AND j.status = :statusJustificacion
                      AND j.justifica = :justificaFalta
                  )";
          $filtroRetardoNoJustificado = "
                  AND NOT EXISTS (
                    SELECT 1
                    FROM {$proyecto['schema']}.{$tablaAsistenciaJustificacion} AS aj
                    INNER JOIN {$proyecto['schema']}.justificaciones AS j ON j.id = aj.justificacion_id
                    WHERE aj.asistencia_id = a.id
                      AND j.status = :statusJustificacion
                      AND j.justifica = :justificaRetardo
                  )";
        }

        $contadoresPersonal = $db->createCommand("
          SELECT
            COALESCE(SUM(CASE WHEN px.tiene_falta = 1 THEN 1 ELSE 0 END), 0) AS faltas,
            COALESCE(SUM(CASE WHEN px.tiene_falta = 0 AND px.total_registros = px.total_completados THEN 1 ELSE 0 END), 0) AS correctos,
            COALESCE(SUM(CASE WHEN px.tiene_retardo_mayor = 1 THEN 1 ELSE 0 END), 0) AS retardos_mayores,
            COALESCE(SUM(CASE WHEN px.tiene_retardo_menor = 1 THEN 1 ELSE 0 END), 0) AS retardos_menores
          FROM (
            SELECT
              a.personal_id,
              COUNT(*) AS total_registros,
              SUM(CASE WHEN a.status_proceso = :completado THEN 1 ELSE 0 END) AS total_completados,
              MAX(CASE
                WHEN a.incidencia = :falta
                  {$filtroFaltaNoJustificada}
                THEN 1 ELSE 0
              END) AS tiene_falta,
              MAX(CASE
                WHEN a.status_proceso = :completado
                  AND a.incidencia IN (:incRetardo, :incRetardoOmitioSalida, :incRetardoFueraHorarioSalida)
                  AND a.tipo_retardo = :retardoMayor
                  {$filtroRetardoNoJustificado}
                THEN 1 ELSE 0
              END) AS tiene_retardo_mayor,
              MAX(CASE
                WHEN a.status_proceso = :completado
                  AND a.incidencia IN (:incRetardo, :incRetardoOmitioSalida, :incRetardoFueraHorarioSalida)
                  AND a.tipo_retardo = :retardoMenor
                  {$filtroRetardoNoJustificado}
                THEN 1 ELSE 0
              END) AS tiene_retardo_menor
            FROM {$proyecto['schema']}.asistencias AS a
            WHERE a.fecha = :fecha AND a.status = :status AND a.fecha_eliminacion IS NULL
            GROUP BY a.personal_id
          ) AS px
        ")
          ->bindValues([
            ':fecha' => $fecha,
            ':status' => 1,
            ':completado' => 2,
            ':falta' => 3,
            ':incRetardo' => 1,
            ':incRetardoOmitioSalida' => 2,
            ':incRetardoFueraHorarioSalida' => 10,
            ':retardoMenor' => 2,
            ':retardoMayor' => 3,
            ':statusJustificacion' => 1,
            ':justificaRetardo' => 1,
            ':justificaFalta' => 4,
          ])
          ->queryOne();

        $resultados[] = [
          'institucionNombre' => $proyecto['nombre'],
          'baseDatosNombre' => $proyecto['schema'],
          'fecha' => $fecha,
          'total' => (int)($contadores['total'] ?? 0),
          'pendientes' => (int)($contadores['pendientes'] ?? 0),
          'iniciadas' => (int)($contadores['iniciadas'] ?? 0),
          'correctas' => (int)($contadores['correctas'] ?? 0),
          'conIncidencia' => (int)($contadores['con_incidencia'] ?? 0),
          'cantidadRegistrosBiometricosDia' => (int)$cantidadRegistrosBiometricosDia,
          'cantidadPersonalDia' => (int)$cantidadPersonalDia,
          'correctos' => (int)($contadoresPersonal['correctos'] ?? 0),
          'faltas' => (int)($contadoresPersonal['faltas'] ?? 0),
          'retardos_mayores' => (int)($contadoresPersonal['retardos_mayores'] ?? 0),
          'retardos_menores' => (int)($contadoresPersonal['retardos_menores'] ?? 0),
        ];
      }

      usort($resultados, function ($a, $b) {
        return strcmp($a['institucionNombre'], $b['institucionNombre']);
      });

      return $resultados;
    } catch (\Exception $ex) {
      return ['errorMessage' => $ex->getMessage()];
    }
  }

  private static function getTablaAsistenciaJustificacion(\yii\db\Connection $db, string $schema): ?string {
    $tabla = $db->createCommand("
      SELECT t.table_name
      FROM information_schema.tables AS t
      WHERE t.table_schema = :schema
        AND t.table_name IN (
          'asistencias_justificaciones',
          'asistencia_justificacion',
          'asistencia_justificaciones',
          'asistencias_justificacion'
        )
      ORDER BY CASE t.table_name
        WHEN 'asistencias_justificaciones' THEN 1
        WHEN 'asistencia_justificacion' THEN 2
        WHEN 'asistencia_justificaciones' THEN 3
        WHEN 'asistencias_justificacion' THEN 4
        ELSE 99
      END
      LIMIT 1
    ")
      ->bindValue(':schema', $schema)
      ->queryScalar();

    if ($tabla) {
      return (string)$tabla;
    }

    $tabla = $db->createCommand("
      SELECT c.table_name
      FROM information_schema.columns AS c
      WHERE c.table_schema = :schema
        AND c.column_name IN ('asistencia_id', 'justificacion_id')
      GROUP BY c.table_name
      HAVING COUNT(DISTINCT c.column_name) = 2
      ORDER BY CASE
        WHEN c.table_name LIKE '%asistencia%justificacion%' THEN 0
        ELSE 1
      END, c.table_name
      LIMIT 1
    ")
      ->bindValue(':schema', $schema)
      ->queryScalar();

    return $tabla ? (string)$tabla : null;
  }
}
