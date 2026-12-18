<?php
session_start();
require_once 'db.php';

// Zona horaria consistente para evitar desfases con NOW() / DATE_ADD()
date_default_timezone_set('America/Argentina/Buenos_Aires');
if (isset($conexion) && $conexion instanceof mysqli) {
    @$conexion->query("SET time_zone = '-03:00'");
}

header('Content-Type: application/json');

// 1. Verificación de seguridad básica (Debe estar logueado)
if (!isset($_SESSION['usuario'])) {
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: No autorizado']);
    exit();
}

$usuario_id = (int)($_SESSION['usuario_id'] ?? 0);
$rol = strtolower(trim($_SESSION['rol'] ?? ''));
$es_staff = in_array($rol, ['administrador', 'tecnico', 'técnico'], true);
$es_admin = ($rol === 'administrador');

// 2. Procesamiento de la solicitud POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $accion = trim($_POST['accion'] ?? '');

    if ($id <= 0 || $accion === '') {
        echo json_encode(['status' => 'error', 'message' => 'Datos incompletos para procesar la solicitud']);
        exit();
    }

    // Restricción de acciones administrativas/técnicas
    $acciones_staff = ['asignar', 'extender_tiempo', 'mantenimiento', 'resolver', 'editar_basico', 'editar_ticket_base'];
    if (in_array($accion, $acciones_staff, true) && !$es_staff) {
        echo json_encode(['status' => 'error', 'message' => 'No tiene permisos para realizar esta acción']);
        exit();
    }

    if ($accion === 'extender_tiempo' && !$es_admin) {
        echo json_encode(['status' => 'error', 'message' => 'Solo un administrador puede extender el plazo']);
        exit();
    }

    $stmt = null;
    $nueva_fecha_limite = null;

    switch ($accion) {
        // ACCIÓN: EDITAR TIPO Y PRIORIDAD ESPECÍFICOS
        case 'editar_ticket_base':
            $tipo = trim($_POST['tipo'] ?? '');
            $prioridad = trim($_POST['prioridad'] ?? '');

            if ($tipo === '' || $prioridad === '') {
                echo json_encode(['status' => 'error', 'message' => 'El tipo de solicitud y la prioridad son obligatorios']);
                exit();
            }

            if (!$es_staff) {
                $stmt = $conexion->prepare("UPDATE tickets SET tipo = ?, prioridad = ? WHERE id = ? AND solicitante_id = ?");
                $stmt->bind_param("ssii", $tipo, $prioridad, $id, $usuario_id);
            } else {
                $stmt = $conexion->prepare("UPDATE tickets SET tipo = ?, prioridad = ? WHERE id = ?");
                $stmt->bind_param("ssi", $tipo, $prioridad, $id);
            }
            break;

        // ACCIÓN: EDITAR DATOS BÁSICOS COMPLETOS (ASUNTO, DESCRIPCIÓN, TIPO Y PRIORIDAD)
        case 'editar_basico':
            $asunto = trim($_POST['asunto'] ?? '');
            $descripcion = trim($_POST['descripcion'] ?? '');
            $tipo = trim($_POST['tipo'] ?? '');
            $prioridad = trim($_POST['prioridad'] ?? '');

            if ($asunto === '' || $descripcion === '' || $tipo === '' || $prioridad === '') {
                echo json_encode(['status' => 'error', 'message' => 'Título, descripción, tipo y prioridad son obligatorios']);
                exit();
            }

            if (!$es_staff) {
                $stmt = $conexion->prepare("UPDATE tickets SET asunto = ?, descripcion = ?, tipo = ?, prioridad = ?, fecha_limite = COALESCE(fecha_limite, DATE_ADD(NOW(), INTERVAL 24 HOUR)) WHERE id = ? AND solicitante_id = ?");
                $stmt->bind_param("ssssii", $asunto, $descripcion, $tipo, $prioridad, $id, $usuario_id);
            } else {
                $stmt = $conexion->prepare("UPDATE tickets SET asunto = ?, descripcion = ?, tipo = ?, prioridad = ?, fecha_limite = COALESCE(fecha_limite, DATE_ADD(NOW(), INTERVAL 24 HOUR)) WHERE id = ?");
                $stmt->bind_param("ssssi", $asunto, $descripcion, $tipo, $prioridad, $id);
            }
            break;

        // ACCIÓN: ASIGNAR TÉCNICO
        case 'asignar':
            if (!isset($_POST['tecnico_id']) || (int)$_POST['tecnico_id'] <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'Debe seleccionar un técnico']);
                exit();
            }
            $tecnico_id = (int)$_POST['tecnico_id'];

            $stmt = $conexion->prepare("UPDATE tickets SET tecnico_id = ?, estado = 'En curso', detalle_resolucion = NULL, fecha_limite = DATE_ADD(NOW(), INTERVAL 48 HOUR) WHERE id = ?");
            $stmt->bind_param("ii", $tecnico_id, $id);
            break;

        // ACCIÓN: EXTENDER TIEMPO (si fecha_limite es NULL o ya expiró, parte de NOW())
        case 'extender_tiempo':
            $horas = isset($_POST['horas']) ? (int)$_POST['horas'] : 0;
            if (!in_array($horas, [24, 48, 72], true)) {
                echo json_encode(['status' => 'error', 'message' => 'Intervalo de tiempo no válido']);
                exit();
            }

            $stmt_check = $conexion->prepare("SELECT fecha_limite, fecha_creacion FROM tickets WHERE id = ? LIMIT 1");
            $stmt_check->bind_param("i", $id);
            $stmt_check->execute();
            $res_check = $stmt_check->get_result();
            $ticket_actual = $res_check ? $res_check->fetch_assoc() : null;
            if ($stmt_check) $stmt_check->close();

            if (!$ticket_actual) {
                echo json_encode(['status' => 'error', 'message' => 'Ticket no encontrado']);
                exit();
            }

            $ahora = new DateTime('now');
            $base = null;

            if (!empty($ticket_actual['fecha_limite'])) {
                $dt_limite = new DateTime($ticket_actual['fecha_limite']);
                // Evita que un ticket vencido quede con un plazo residual menor al solicitado
                $base = ($dt_limite > $ahora) ? $dt_limite : clone $ahora;
            } else {
                $base = clone $ahora;
            }

            $base->modify("+{$horas} hours");
            $nueva_fecha_sql = $base->format('Y-m-d H:i:s');
            $nueva_fecha_limite = $base->format('Y-m-d\TH:i:sP');

            $stmt = $conexion->prepare("UPDATE tickets SET fecha_limite = ? WHERE id = ?");
            $stmt->bind_param("si", $nueva_fecha_sql, $id);
            break;

        // ACCIÓN: PROGRAMAR MANTENIMIENTO
        case 'mantenimiento':
            $fecha = trim($_POST['fecha'] ?? '');
            $detalle = trim($_POST['detalle'] ?? '');

            if ($fecha === '' || $detalle === '') {
                echo json_encode(['status' => 'error', 'message' => 'Fecha y descripción de mantenimiento son obligatorios']);
                exit();
            }

            $stmt = $conexion->prepare("UPDATE tickets SET estado = 'Mantenimiento', fecha_mantenimiento = ?, detalle_resolucion = ? WHERE id = ?");
            $stmt->bind_param("ssi", $fecha, $detalle, $id);
            break;

        // ACCIÓN: RESOLVER TICKET
        case 'resolver':
            $estado = trim($_POST['estado'] ?? '');
            $detalle = trim($_POST['detalle'] ?? '');
            $stmt = $conexion->prepare("UPDATE tickets SET estado = ?, detalle_resolucion = ? WHERE id = ?");
            $stmt->bind_param("ssi", $estado, $detalle, $id);
            break;

        default:
            echo json_encode(['status' => 'error', 'message' => 'La acción solicitada no es válida']);
            exit();
    }

    // 3. Ejecución y respuesta
    if ($stmt && $stmt->execute()) {
        $stmt->close();

        // Calcular los nuevos contadores globales de tickets en tiempo real
        $stats_res = $conexion->query("SELECT
            COUNT(*) as total,
            SUM(CASE WHEN estado = 'Nuevo' THEN 1 ELSE 0 END) as nuevos,
            SUM(CASE WHEN estado = 'En curso' THEN 1 ELSE 0 END) as en_curso,
            SUM(CASE WHEN estado = 'Resuelto' THEN 1 ELSE 0 END) as resueltos,
            SUM(CASE WHEN estado = 'Cerrado' THEN 1 ELSE 0 END) as cerrados
            FROM tickets");
        $stats = $stats_res ? $stats_res->fetch_assoc() : null;

        $respuesta = [
            'status' => 'success',
            'stats' => $stats
        ];
        if ($nueva_fecha_limite !== null) {
            $respuesta['nueva_fecha_limite'] = $nueva_fecha_limite;
        }

        echo json_encode($respuesta);
    } else {
        $errorMsg = $stmt ? $stmt->error : $conexion->error;
        echo json_encode(['status' => 'error', 'message' => 'Error en la base de datos: ' . $errorMsg]);
        if ($stmt) $stmt->close();
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Método no permitido']);
}