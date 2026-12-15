<?php
session_start();
require_once 'db.php'; // Conexión a la base de datos

// Bandera para habilitar/deshabilitar el acceso demo rápido en la muestra
$habilitar_demo_login = true;

// Importar clases de PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/Exception.php';
require 'PHPMailer/PHPMailer.php';
require 'PHPMailer/SMTP.php';

$error = "";
$success = "";
$mostrar_modal_registro = false; // Bandera de control para levantar el formulario de registro

// Banderas para persistencia de modales de administración
$mostrar_modal_baja = false;
$mostrar_modal_editar = false;
$usuario_a_editar = null;

// Bandera para forzar cambio de clave vencida vía Modal
$mostrar_modal_cambio_clave = false;

/**
 * Función auxiliar para validar la fortaleza de la contraseña
 */
function validarFormatoPassword($password) {
    $patron = '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,16}$/';
    return preg_match($patron, $password);
}

/**
 * Función auxiliar para configurar y enviar correos
 */
function enviarCorreo($destinatario, $asunto, $cuerpo, $replyTo = null) {
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com'; 
        $mail->SMTPAuth   = true;
        $mail->Username   = 'testadministrador@gmail.com'; 
        $mail->Password   = 'qybz utdg jdor lacj'; 
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom('testadministrador@gmail.com', 'NEO ADMIN SYSTEM');
        $mail->addAddress($destinatario); 

        if ($replyTo) {
            $mail->addReplyTo($replyTo);
        }

        $mail->isHTML(true);
        $mail->Subject = $asunto;
        $mail->Body    = $cuerpo;

        $mail->send();
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// Consulta para obtener dinámicamente las áreas/sectores existentes en la base de datos
$res_areas_select = $conexion->query("SELECT DISTINCT area FROM usuarios WHERE area IS NOT NULL AND area != '' ORDER BY area ASC");
$opciones_sectores = "";
if ($res_areas_select) {
    while($ar = $res_areas_select->fetch_assoc()){
        $nombre_area = htmlspecialchars($ar['area'], ENT_QUOTES);
        $opciones_sectores .= "<option value='{$nombre_area}'>{$nombre_area}</option>";
    }
}

// ENDPOINT AJAX: ENVIAR CONSULTA DESDE LA TERMINAL DE AYUDA (BOT)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_GET['action']) && $_GET['action'] == 'enviar_consulta_bot') {
    ob_clean();
    header('Content-Type: application/json');

    $comentario = trim($_POST['comentario'] ?? '');
    $email_usuario = trim($_POST['email'] ?? '');

    if (empty($comentario) || empty($email_usuario) || !filter_var($email_usuario, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Datos incompletos o correo inválido.']);
        exit();
    }

    $destinatario = 'testadministrador@gmail.com';
    $asunto = 'terminal de ayuda';
    $cuerpo = "<div style='font-family: sans-serif; padding: 25px; background: #0f172a; color: #ffffff; border-radius: 12px; border: 1px solid #38bdf8;'>
                <h3 style='color: #38bdf8; margin-top: 0;'>Nueva Consulta - Terminal de Ayuda</h3>
                <p><strong>Correo de contacto:</strong> {$email_usuario}</p>
                <p><strong>Mensaje / Consulta:</strong></p>
                <div style='background: #1e293b; padding: 15px; border-radius: 8px; color: #e2e8f0; font-size: 14px;'>
                    " . nl2br(htmlspecialchars($comentario)) . "
                </div>
               </div>";

    if (enviarCorreo($destinatario, $asunto, $cuerpo, $email_usuario)) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'No se pudo enviar el correo de soporte.']);
    }
    exit();
}

// 0. LÓGICA DE LOGIN DEMO AUTOMÁTICO POR ROL
if ($habilitar_demo_login && $_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_demo_login'])) {
    $rol_solicitado = strtolower(trim($_POST['demo_rol'] ?? ''));

    $roles_equivalentes = [];
    if ($rol_solicitado === 'administrador' || $rol_solicitado === 'admin') {
        $roles_equivalentes = ['administrador', 'admin', 'administrador global'];
    } elseif ($rol_solicitado === 'tecnico' || $rol_solicitado === 'técnico') {
        $roles_equivalentes = ['tecnico', 'técnico', 'tecnico ti', 'técnico ti'];
    } elseif ($rol_solicitado === 'operario' || $rol_solicitado === 'operativo') {
        $roles_equivalentes = ['operario', 'operativo', 'usuario'];
    }

    if (!empty($roles_equivalentes)) {
        $placeholders = implode(',', array_fill(0, count($roles_equivalentes), '?'));
        $types = str_repeat('s', count($roles_equivalentes));

        $stmt_demo = $conexion->prepare(
            "SELECT id, usuario, rol, foto_perfil 
             FROM usuarios 
             WHERE LOWER(TRIM(rol)) IN ($placeholders) 
             ORDER BY id ASC 
             LIMIT 1"
        );
        $stmt_demo->bind_param($types, ...$roles_equivalentes);
        $stmt_demo->execute();
        $res_demo = $stmt_demo->get_result();

        if ($row_demo = $res_demo->fetch_assoc()) {
            session_regenerate_id(true);
            $_SESSION['usuario_id'] = $row_demo['id'];
            $_SESSION['usuario']    = $row_demo['usuario'];
            $_SESSION['rol']        = $row_demo['rol'];
            $_SESSION['foto_perfil'] = !empty($row_demo['foto_perfil']) ? $row_demo['foto_perfil'] : 'default.png';
            $_SESSION['forzar_cambio_clave'] = false;
            $_SESSION['modo_demo'] = true;

            header("Location: dashboard.php");
            exit();
        } else {
            $error = "Demo no disponible: no se encontró ningún usuario con rol '{$rol_solicitado}' en la base de datos.";
        }
    } else {
        $error = "Rol demo no válido.";
    }
}

// 1. LÓGICA DE LOGIN NORMAL
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_login'])) {
    $user = trim($_POST['usuario']);
    $pass = $_POST['password'];

    $stmt = $conexion->prepare("SELECT id, usuario, email, password, rol, foto_perfil, ultima_modificacion_pass FROM usuarios WHERE usuario = ? OR email = ?");
    $stmt->bind_param("ss", $user, $user);
    $stmt->execute();
    $resultado = $stmt->get_result();

    if ($row = $resultado->fetch_assoc()) {
        if (password_verify($pass, $row['password']) || $pass == $row['password']) {
            $fecha_pass_str = $row['ultima_modificacion_pass'] ?? null;
            $dias_restantes = 30;

            if (!empty($fecha_pass_str)) {
                $fecha_pass = new DateTime($fecha_pass_str);
                $fecha_actual = new DateTime();
                $dias_transcurridos = (int)$fecha_actual->diff($fecha_pass)->days;
                $dias_restantes = max(0, 30 - $dias_transcurridos);
            } else {
                $dias_restantes = 0;
            }

            if ($dias_restantes <= 0) {
                $_SESSION['id_caducado'] = $row['id'];
                $_SESSION['usuario_caducado'] = $row['usuario'];
                $_SESSION['rol_caducado'] = $row['rol'];
                $_SESSION['foto_perfil_caducado'] = !empty($row['foto_perfil']) ? $row['foto_perfil'] : 'default.png';
                
                $mostrar_modal_cambio_clave = true;
            } else {
                $_SESSION['usuario_id'] = $row['id'];
                $_SESSION['usuario']    = $row['usuario'];
                $_SESSION['rol']        = $row['rol'];
                $_SESSION['foto_perfil'] = !empty($row['foto_perfil']) ? $row['foto_perfil'] : 'default.png';
                $_SESSION['forzar_cambio_clave'] = false;
                $_SESSION['modo_demo'] = false;
                
                if ($dias_restantes <= 7) {
                    $_SESSION['mostrar_alerta_clave'] = true;
                    $_SESSION['dias_restantes_clave'] = $dias_restantes;
                }
                
                header("Location: dashboard.php");
                exit();
            }
        } else {
            $error = "Acceso denegado: Credenciales inválidas.";
        }
    } else {
        $error = "Usuario o correo no registrado en la red.";
    }
}

// 1.1 PROCESAMIENTO DE CAMBIO OBLIGATORIO DE CLAVE CADUCADA
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_cambiar_clave_expirada'])) {
    $pass1 = $_POST['nueva_password_expirada'];
    $pass2 = $_POST['confirmar_password_expirada'];
    $user_id_exp = $_SESSION['id_caducado'] ?? null;

    if (!$user_id_exp) {
        $error = "Sesión expirada. Intente iniciar sesión nuevamente.";
    } elseif (empty($pass1) || empty($pass2)) {
        $error = "Por favor complete ambos campos de contraseña.";
        $mostrar_modal_cambio_clave = true;
    } elseif ($pass1 !== $pass2) {
        $error = "Las contraseñas no coinciden. Intente nuevamente.";
        $mostrar_modal_cambio_clave = true;
    } elseif (!validarFormatoPassword($pass1)) {
        $error = "La contraseña debe tener de 8 a 16 caracteres, incluir al menos una mayúscula, una minúscula, un número y un carácter especial.";
        $mostrar_modal_cambio_clave = true;
    } else {
        $pass_hash = password_hash($pass1, PASSWORD_BCRYPT);
        $fecha_actual = date('Y-m-d H:i:s');

        $stmt_upd_pass = $conexion->prepare("UPDATE usuarios SET password = ?, ultima_modificacion_pass = ? WHERE id = ?");
        $stmt_upd_pass->bind_param("ssi", $pass_hash, $fecha_actual, $user_id_exp);

        if ($stmt_upd_pass->execute()) {
            $_SESSION['usuario_id']  = $_SESSION['id_caducado'];
            $_SESSION['usuario']     = $_SESSION['usuario_caducado'];
            $_SESSION['rol']         = $_SESSION['rol_caducado'];
            $_SESSION['foto_perfil'] = $_SESSION['foto_perfil_caducado'];

            unset($_SESSION['id_caducado'], $_SESSION['usuario_caducado'], $_SESSION['rol_caducado'], $_SESSION['foto_perfil_caducado']);

            header("Location: dashboard.php");
            exit();
        } else {
            $error = "Error al actualizar la contraseña en la base de datos.";
            $mostrar_modal_cambio_clave = true;
        }
    }
}

// 2.0 ACCESO DEMO DE ADMINISTRADOR PARA GESTIÓN DE USUARIOS (SIN CLAVE NI CONTRASEÑA)
if ($habilitar_demo_login && $_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_demo_verificar_admin'])) {
    $stmt_demo_admin = $conexion->prepare(
        "SELECT id, usuario, rol 
         FROM usuarios 
         WHERE LOWER(TRIM(rol)) IN ('administrador', 'admin', 'administrador global') 
         ORDER BY id ASC 
         LIMIT 1"
    );
    $stmt_demo_admin->execute();
    $res_demo_admin = $stmt_demo_admin->get_result();

    if ($row_demo_admin = $res_demo_admin->fetch_assoc()) {
        $mostrar_modal_registro = true;
    } else {
        $error = "Demo no disponible: no se encontró ningún Administrador en la base de datos.";
    }
}

// 2. VERIFICACIÓN DE CREDENCIALES DE ADMINISTRADOR
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_verificar_admin'])) {
    $admin_user = trim($_POST['admin_usuario']);
    $admin_pass = $_POST['admin_password'];

    $stmt = $conexion->prepare("SELECT password, rol FROM usuarios WHERE usuario = ? OR email = ?");
    $stmt->bind_param("ss", $admin_user, $admin_user);
    $stmt->execute();
    $resultado = $stmt->get_result();

    if ($row = $resultado->fetch_assoc()) {
        if (password_verify($admin_pass, $row['password']) || $admin_pass == $row['password']) {
            $rol_limpio = strtolower(trim($row['rol']));
            if ($rol_limpio == 'admin' || $rol_limpio == 'administrador' || $rol_limpio == 'administrador global') {
                $mostrar_modal_registro = true; 
            } else {
                $error = "Acceso denegado: Su cuenta no posee privilegios de Administrador.";
            }
        } else {
            $error = "Autenticación de Administrador fallida: Contraseña incorrecta.";
        }
    } else {
        $error = "El usuario administrador ingresado no existe.";
    }
}

// 3. PROCESAR REGISTRO DEL NUEVO USUARIO
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_registrar_usuario'])) {
    $nombre_completo = trim($_POST['nombre_completo']);
    $nuevo_user      = trim($_POST['nuevo_usuario']);
    $email           = trim($_POST['email']);
    $dni             = trim($_POST['dni']);
    $rol             = $_POST['rol'];
    $area            = trim($_POST['area']);
    $pass1           = $_POST['nueva_password'];

    $mostrar_modal_registro = true;

    if (!validarFormatoPassword($pass1)) {
        $error = "Error de complejidad: La clave debe tener entre 8 y 16 caracteres, incluir al menos una mayúscula, una minúscula, un número y un carácter especial.";
    } else {
        $nombre_foto = 'default.png';
        if (isset($_FILES['foto_perfil']) && $_FILES['foto_perfil']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath   = $_FILES['foto_perfil']['tmp_name'];
            $fileName      = $_FILES['foto_perfil']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

            if (in_array($fileExtension, $allowedExtensions)) {
                $nombre_foto = 'user_' . time() . '_' . uniqid() . '.' . $fileExtension;
                $uploadFileDir = 'img/';
                if (!is_dir($uploadFileDir)) {
                    mkdir($uploadFileDir, 0755, true);
                }
                move_uploaded_file($fileTmpPath, $uploadFileDir . $nombre_foto);
            }
        }

        $stmt_check = $conexion->prepare("SELECT id FROM usuarios WHERE usuario = ? OR email = ? OR dni = ?");
        $stmt_check->bind_param("sss", $nuevo_user, $email, $dni);
        $stmt_check->execute();
        $res_check = $stmt_check->get_result();

        if ($res_check->num_rows > 0) {
            $error = "Error de protocolo: El usuario, correo electrónico o DNI ya se encuentra registrado en el sistema.";
        } else {
            $pass_hash = password_hash($pass1, PASSWORD_BCRYPT);
            $fecha_actual = date('Y-m-d H:i:s');

            $stmt_ins = $conexion->prepare("INSERT INTO usuarios (nombre_completo, usuario, email, dni, password, rol, area, foto_perfil, ultima_modificacion_pass) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt_ins->bind_param("sssssssss", $nombre_completo, $nuevo_user, $email, $dni, $pass_hash, $rol, $area, $nombre_foto, $fecha_actual);

            if ($stmt_ins->execute()) {
                $success = "El usuario se ha registrado exitosamente en la base de datos.";
            } else {
                $error = "Error de sistema: No se pudo registrar el usuario. " . $conexion->error;
            }
        }
    }
}

// LÓGICA DE BAJA DE USUARIO (Con transacción y manejo seguro de claves foráneas)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_baja_usuario'])) {
    $id_baja = $_POST['id_baja'];
    
    $conexion->begin_transaction();
    
    try {
        $stmt_liberar_tec = $conexion->prepare("UPDATE tickets SET tecnico_id = NULL WHERE tecnico_id = ?");
        $stmt_liberar_tec->bind_param("i", $id_baja);
        $stmt_liberar_tec->execute();

        $stmt_liberar_sol = $conexion->prepare("UPDATE tickets SET solicitante_id = NULL WHERE solicitante_id = ?");
        $stmt_liberar_sol->bind_param("i", $id_baja);
        $stmt_liberar_sol->execute();

        $stmt_del = $conexion->prepare("DELETE FROM usuarios WHERE id = ?");
        $stmt_del->bind_param("i", $id_baja);
        $stmt_del->execute();

        $conexion->commit();
        $success = "El usuario ha sido dado de baja del sistema con éxito.";
    } catch (Exception $e) {
        $conexion->rollback();
        $error = "Error de sistema: No se pudo eliminar el registro de la red. " . $e->getMessage();
        $mostrar_modal_baja = true;
    }
}

// LÓGICA DE BÚSQUEDA PARA EDITAR
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_buscar_editar'])) {
    $busqueda = trim($_POST['busqueda_editar']);
    
    $stmt_edit_search = $conexion->prepare("SELECT * FROM usuarios WHERE id = ? OR usuario = ? OR dni = ? OR email = ?");
    $stmt_edit_search->bind_param("ssss", $busqueda, $busqueda, $busqueda, $busqueda);
    $stmt_edit_search->execute();
    $res_edit = $stmt_edit_search->get_result();
    
    if ($row_edit = $res_edit->fetch_assoc()) {
        $usuario_a_editar = $row_edit;
        $mostrar_modal_editar = true;
    } else {
        $error = "No se encontró ningún usuario con los criterios especificados para su edición.";
        $mostrar_modal_registro = true;
    }
}

// LÓGICA DE ACTUALIZACIÓN / GUARDAR EDICIÓN
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_actualizar_usuario'])) {
    $id_edit         = $_POST['id_editar'];
    $nombre_completo = trim($_POST['nombre_completo']);
    $nuevo_user      = trim($_POST['nuevo_usuario']);
    $email           = trim($_POST['email']);
    $dni             = trim($_POST['dni']);
    $rol             = $_POST['rol'];
    $area            = trim($_POST['area']);
    $pass1           = $_POST['nueva_password'];

    if (!empty($pass1) && !validarFormatoPassword($pass1)) {
        $error = "Error de complejidad: La nueva clave debe tener entre 8 y 16 caracteres, incluir al menos una mayúscula, una minúscula, un número y un carácter especial.";
        $mostrar_modal_editar = true;
        $stmt_reload = $conexion->prepare("SELECT * FROM usuarios WHERE id = ?");
        $stmt_reload->bind_param("i", $id_edit);
        $stmt_reload->execute();
        $usuario_a_editar = $stmt_reload->get_result()->fetch_assoc();
    } else {
        $stmt_check = $conexion->prepare("SELECT id FROM usuarios WHERE (usuario = ? OR email = ? OR dni = ?) AND id != ?");
        $stmt_check->bind_param("sssi", $nuevo_user, $email, $dni, $id_edit);
        $stmt_check->execute();
        $res_check = $stmt_check->get_result();

        if ($res_check->num_rows > 0) {
            $error = "Error de conflicto: Los nuevos datos ingresados pertenecen a otro usuario.";
            $mostrar_modal_editar = true;
            $stmt_reload = $conexion->prepare("SELECT * FROM usuarios WHERE id = ?");
            $stmt_reload->bind_param("i", $id_edit);
            $stmt_reload->execute();
            $usuario_a_editar = $stmt_reload->get_result()->fetch_assoc();
        } else {
            $nueva_foto = null;
            if (isset($_FILES['foto_perfil']) && $_FILES['foto_perfil']['error'] === UPLOAD_ERR_OK) {
                $fileTmpPath   = $_FILES['foto_perfil']['tmp_name'];
                $fileName      = $_FILES['foto_perfil']['name'];
                $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

                if (in_array($fileExtension, $allowedExtensions)) {
                    $nueva_foto = 'user_' . time() . '_' . uniqid() . '.' . $fileExtension;
                    $uploadFileDir = 'img/';
                    if (!is_dir($uploadFileDir)) {
                        mkdir($uploadFileDir, 0755, true);
                    }
                    move_uploaded_file($fileTmpPath, $uploadFileDir . $nueva_foto);
                }
            }

            $fecha_actual = date('Y-m-d H:i:s');

            if (!empty($pass1) && $nueva_foto !== null) {
                $pass_hash = password_hash($pass1, PASSWORD_BCRYPT);
                $stmt_upd = $conexion->prepare("UPDATE usuarios SET nombre_completo=?, usuario=?, email=?, dni=?, password=?, rol=?, area=?, foto_perfil=?, ultima_modificacion_pass=? WHERE id=?");
                $stmt_upd->bind_param("sssssssssi", $nombre_completo, $nuevo_user, $email, $dni, $pass_hash, $rol, $area, $nueva_foto, $fecha_actual, $id_edit);
            } else if (!empty($pass1)) {
                $pass_hash = password_hash($pass1, PASSWORD_BCRYPT);
                $stmt_upd = $conexion->prepare("UPDATE usuarios SET nombre_completo=?, usuario=?, email=?, dni=?, password=?, rol=?, area=?, ultima_modificacion_pass=? WHERE id=?");
                $stmt_upd->bind_param("ssssssssi", $nombre_completo, $nuevo_user, $email, $dni, $pass_hash, $rol, $area, $fecha_actual, $id_edit);
            } else if ($nueva_foto !== null) {
                $stmt_upd = $conexion->prepare("UPDATE usuarios SET nombre_completo=?, usuario=?, email=?, dni=?, rol=?, area=?, foto_perfil=? WHERE id=?");
                $stmt_upd->bind_param("sssssssi", $nombre_completo, $nuevo_user, $email, $dni, $rol, $area, $nueva_foto, $id_edit);
            } else {
                $stmt_upd = $conexion->prepare("UPDATE usuarios SET nombre_completo=?, usuario=?, email=?, dni=?, rol=?, area=? WHERE id=?");
                $stmt_upd->bind_param("ssssssi", $nombre_completo, $nuevo_user, $email, $dni, $rol, $area, $id_edit);
            }

            if ($stmt_upd->execute()) {
                if (isset($_SESSION['usuario_id']) && $_SESSION['usuario_id'] == $id_edit && $nueva_foto !== null) {
                    $_SESSION['foto_perfil'] = $nueva_foto;
                }
                $success = "La ficha de usuario ha sido actualizada con éxito.";
            } else {
                $error = "Error de sistema: Fallo al actualizar los datos.";
            }
        }
    }
}

// 4. LÓGICA DE RECUPERACIÓN DE CLAVE
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_recuperar'])) {
    $email_rec = trim($_POST['email_recuperacion']);
    
    $protocolo = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? "https" : "http";
    $directorio_actual = dirname($_SERVER['SCRIPT_NAME']);
    $directorio_limpio = ($directorio_actual == '/' || $directorio_actual == '\\') ? '' : $directorio_actual;
    $url_restablecer = $protocolo . "://" . $_SERVER['HTTP_HOST'] . $directorio_limpio . "/restablecer.php?user=" . urlencode($email_rec);

    $asunto = "🔐 Recuperación de Acceso - NEO ADMIN";
    $cuerpo = "<div style='font-family: sans-serif; padding: 30px; background: #020617; color: white; border-radius: 15px; border: 1px solid #38bdf8;'>
                <h2 style='color: #38bdf8; text-align: center;'>NEO ADMIN SYSTEM</h2>
                <p>Se ha solicitado un enlace de recuperación para esta cuenta.</p>
                <p style='text-align: center; margin-top: 20px;'>
                    <a href='$url_restablecer' style='display: inline-block; padding: 12px 25px; background: #38bdf8; color: #020617; text-decoration: none; border-radius: 5px; font-weight: bold;'>RESTABLECER CLAVE</a>
                </p>
                <p style='margin-top: 20px; font-size: 12px; color: #94a3b8;'>Si el botón no funciona, copia y pega la siguiente URL en tu navegador:<br><a href='$url_restablecer' style='color: #38bdf8;'>$url_restablecer</a></p>
               </div>";

    if (enviarCorreo($email_rec, $asunto, $cuerpo)) {
        $success = "Protocolo de recuperación enviado con éxito. Revisa tu correo.";
    } else {
        $error = "Error de protocolo: Fallo en la conexión con el servidor de seguridad.";
    }
}

// Endpoints AJAX para búsquedas
if (isset($_GET['action']) && $_GET['action'] == 'buscar_nodo_baja' && isset($_GET['term'])) {
    ob_clean();
    header('Content-Type: application/json');
    $term_limpio = trim($_GET['term']);
    $term_like = "%" . $term_limpio . "%";
    
    $stmt_ajax = $conexion->prepare("SELECT id, nombre_completo, usuario, dni, rol, area FROM usuarios WHERE id = ? OR nombre_completo LIKE ? OR usuario LIKE ? OR dni LIKE ? OR rol LIKE ? OR area LIKE ? LIMIT 5");
    $stmt_ajax->bind_param("ssssss", $term_limpio, $term_like, $term_like, $term_like, $term_like, $term_like);
    $stmt_ajax->execute();
    $res_ajax = $stmt_ajax->get_result();
    $usuarios_encontrados = [];
    while ($r = $res_ajax->fetch_assoc()) {
        $usuarios_encontrados[] = $r;
    }
    echo json_encode($usuarios_encontrados);
    exit();
}

if (isset($_GET['action']) && $_GET['action'] == 'buscar_nodo_editar' && isset($_GET['term'])) {
    ob_clean();
    header('Content-Type: application/json');
    $term_limpio = trim($_GET['term']);
    $term_like = "%" . $term_limpio . "%";
    
    $stmt_ajax = $conexion->prepare("SELECT id, nombre_completo, usuario, dni, rol, area FROM usuarios WHERE id = ? OR nombre_completo LIKE ? OR usuario LIKE ? OR dni LIKE ? OR rol LIKE ? OR area LIKE ? LIMIT 5");
    $stmt_ajax->bind_param("ssssss", $term_limpio, $term_like, $term_like, $term_like, $term_like, $term_like);
    $stmt_ajax->execute();
    $res_ajax = $stmt_ajax->get_result();
    $usuarios_encontrados = [];
    while ($r = $res_ajax->fetch_assoc()) {
        $usuarios_encontrados[] = $r;
    }
    echo json_encode($usuarios_encontrados);
    exit();
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NEO ADMIN | Secure Access</title>
    <link href="https://fonts.googleapis.com/css2?family=Orbitron:wght@400;700&family=Plus+Jakarta+Sans:wght@300;400;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <style>
        :root {
            --neon-blue: #38bdf8;
            --deep-space: #020617;
            --glass: rgba(15, 23, 42, 0.85);
            --success-glow: rgba(16, 185, 129, 0.2);
            --error-glow: rgba(239, 68, 68, 0.2);
            --neon-red: #f43f5e;
            --neon-yellow: #eab308;
        }

        body {
            background-image: url('img/neoadmin.png');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            background-attachment: fixed;
            font-family: 'Plus Jakarta Sans', sans-serif;
            color: white;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
            padding: 20px 0;
            overflow-x: hidden;
            position: relative;
        }

        body::before {
            content: "";
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle at center, rgba(2, 6, 23, 0.4) 0%, rgba(2, 6, 23, 0.9) 100%);
            z-index: 0;
        }

        body::after {
            content: "";
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background-image: linear-gradient(rgba(56, 189, 248, 0.05) 1px, transparent 1px), 
                              linear-gradient(90deg, rgba(56, 189, 248, 0.05) 1px, transparent 1px);
            background-size: 45px 45px;
            z-index: 1;
            pointer-events: none;
        }

        #global-loading-overlay {
            position: fixed;
            top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(2, 6, 23, 0.85);
            backdrop-filter: blur(10px);
            z-index: 9999;
            display: none;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }

        .spinner-neon {
            width: 70px;
            height: 70px;
            border: 5px solid rgba(56, 189, 248, 0.2);
            border-top: 5px solid var(--neon-blue);
            border-radius: 50%;
            animation: spin 1s linear infinite;
            box-shadow: 0 0 25px rgba(56, 189, 248, 0.5);
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .login-card {
            position: relative;
            z-index: 10;
            background: var(--glass);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(56, 189, 248, 0.3);
            border-radius: 28px;
            padding: 35px 45px;
            width: 100%;
            max-width: 450px;
            box-shadow: 0 25px 60px rgba(0, 0, 0, 0.8);
            animation: fadeIn 0.8s ease;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .logo-text {
            font-family: 'Orbitron', sans-serif;
            letter-spacing: 5px;
            color: var(--neon-blue);
            text-shadow: 0 0 15px rgba(56, 189, 248, 0.6);
        }

        .form-control, .form-select {
            background: rgba(2, 6, 23, 0.7);
            border: 1px solid rgba(255, 255, 255, 0.15);
            color: white;
            border-radius: 14px;
            padding: 12px;
            transition: all 0.3s ease;
        }

        .form-control:focus, .form-select:focus {
            background: rgba(2, 6, 23, 0.95);
            border-color: var(--neon-blue);
            box-shadow: 0 0 0 4px rgba(56, 189, 248, 0.2);
            color: white;
        }

        .form-select option {
            background: #0f172a;
            color: white;
        }

        .input-group .btn-toggle-password {
            background: rgba(2, 6, 23, 0.7);
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-left: none;
            color: rgba(255, 255, 255, 0.6);
            border-top-right-radius: 14px;
            border-bottom-right-radius: 14px;
            padding: 0 15px;
            transition: 0.3s;
        }
        .input-group .btn-toggle-password:hover {
            color: var(--neon-blue);
            background: rgba(2, 6, 23, 0.95);
        }

        .btn-neon {
            background: var(--neon-blue);
            color: var(--deep-space);
            font-weight: 800;
            border-radius: 14px;
            padding: 14px;
            width: 100%;
            border: none;
            text-transform: uppercase;
            letter-spacing: 2px;
            transition: 0.4s;
            box-shadow: 0 5px 20px rgba(56, 189, 248, 0.4);
        }

        .btn-neon:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 30px rgba(56, 189, 248, 0.6);
            background: #7dd3fc;
        }

        .btn-outline-neon {
            background: transparent;
            color: var(--neon-blue);
            font-weight: 700;
            border-radius: 14px;
            padding: 11px;
            width: 100%;
            border: 1px solid rgba(56, 189, 248, 0.4);
            text-transform: uppercase;
            letter-spacing: 1px;
            transition: 0.3s;
        }

        .btn-outline-neon:hover {
            background: rgba(56, 189, 248, 0.1);
            border-color: var(--neon-blue);
            color: white;
        }

        /* Estilos rápidos para acceso demo */
        .demo-box {
            background: rgba(2, 6, 23, 0.65);
            border: 1px dashed rgba(56, 189, 248, 0.35);
            border-radius: 18px;
            padding: 14px;
            margin-top: 18px;
        }

        .demo-title {
            font-size: 0.7rem;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: #94a3b8;
            font-weight: 700;
        }

        .btn-demo {
            border-radius: 12px;
            padding: 9px 8px;
            font-size: 0.76rem;
            font-weight: 700;
            border: 1px solid rgba(255, 255, 255, 0.14);
            background: rgba(15, 23, 42, 0.9);
            color: #e2e8f0;
            transition: all 0.25s ease;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }

        .btn-demo:hover {
            transform: translateY(-2px);
            color: #fff;
        }

        .btn-demo-admin:hover {
            border-color: #f43f5e;
            box-shadow: 0 0 15px rgba(244, 63, 94, 0.35);
        }

        .btn-demo-tec:hover {
            border-color: #38bdf8;
            box-shadow: 0 0 15px rgba(56, 189, 248, 0.35);
        }

        .btn-demo-op:hover {
            border-color: #10b981;
            box-shadow: 0 0 15px rgba(16, 185, 129, 0.35);
        }

        .status-alert {
            border-radius: 14px;
            padding: 16px;
            margin-bottom: 20px;
            font-size: 0.85rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 12px;
            border: 1px solid transparent;
        }

        .alert-success { 
            background: var(--success-glow); 
            color: #34d399; 
            border-color: rgba(16, 185, 129, 0.3);
            box-shadow: 0 0 20px rgba(16, 185, 129, 0.1);
        }

        .alert-danger { 
            background: var(--error-glow); 
            color: #f87171; 
            border-color: rgba(239, 68, 68, 0.3);
            box-shadow: 0 0 20px rgba(239, 68, 68, 0.1);
        }

        .support-bot-trigger {
            position: fixed;
            bottom: 30px; right: 30px; width: 65px; height: 65px;
            background: linear-gradient(135deg, var(--neon-blue), #0284c7);
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            cursor: pointer; box-shadow: 0 10px 30px rgba(56, 189, 248, 0.4);
            transition: 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); z-index: 1000;
            border: 2px solid rgba(255,255,255,0.2);
        }

        .support-bot-trigger i { color: var(--deep-space); font-size: 30px; }

        #chatBot {
            position: fixed; bottom: 110px; right: 30px; width: 340px;
            background: #ffffff; border-radius: 20px; box-shadow: 0 20px 50px rgba(0,0,0,0.5);
            display: none; z-index: 1001; overflow: hidden;
        }

        .bot-header { 
            background: var(--neon-blue); padding: 15px 20px; color: var(--deep-space); font-weight: 800;
            display: flex; justify-content: space-between; align-items: center;
        }
        
        .search-results-list {
            max-height: 180px;
            overflow-y: auto;
            background: rgba(2, 6, 23, 0.95);
            border: 1px solid rgba(56, 189, 248, 0.3);
            border-radius: 12px;
            padding: 0;
            list-style: none;
        }
        .search-results-list li {
            padding: 10px 15px;
            cursor: pointer;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            transition: background 0.2s;
            font-size: 0.9rem;
        }
        .search-results-list li:hover {
            background: rgba(56, 189, 248, 0.15);
            color: var(--neon-blue);
        }
    </style>
</head>
<body>

    <!-- PANTALLA DE CARGA / SPINNER GLOBAL -->
    <div id="global-loading-overlay">
        <div class="spinner-neon mb-3"></div>
        <h5 class="text-info fw-bold tracking-widest" id="loading-text" style="font-family: 'Orbitron', sans-serif; letter-spacing: 3px;">PROCESANDO SOLICITUD...</h5>
        <p class="text-white-50 small mt-1">Por favor, espere mientras el servidor responde.</p>
    </div>

    <div class="login-card">
        <div class="text-center mb-4">
            <h1 class="logo-text h2 mb-1">NEO ADMIN</h1>
            <p class="text-white-50 small text-uppercase fw-light" style="letter-spacing: 2px;">Protocolo de Autenticación</p>
        </div>

        <?php if($error && !$mostrar_modal_registro && !$mostrar_modal_cambio_clave && !$mostrar_modal_editar): ?>
            <div class="status-alert alert-danger">
                <i class="bi bi-exclamation-triangle-fill fs-5"></i> <?php echo $error; ?>
            </div>
        <?php endif; ?>
        
        <?php if($success && !$mostrar_modal_registro): ?>
            <div class="status-alert alert-success">
                <i class="bi bi-shield-check fs-5"></i> <?php echo $success; ?>
            </div>
        <?php endif; ?>

        <form action="index.php" method="POST">
            <div class="mb-3">
                <label class="form-label small text-white-50 fw-bold ms-1">USUARIO O EMAIL</label>
                <div class="input-group">
                    <span class="input-group-text bg-transparent border-0 text-white-50"><i class="bi bi-person-badge"></i></span>
                    <input type="text" name="usuario" class="form-control" placeholder="Usuario o Correo" required>
                </div>
            </div>
            <div class="mb-4">
                <label class="form-label small text-white-50 fw-bold ms-1">CONTRASEÑA</label>
                <div class="input-group">
                    <span class="input-group-text bg-transparent border-0 text-white-50"><i class="bi bi-shield-lock"></i></span>
                    <input type="password" name="password" id="login_password" class="form-control border-end-0" placeholder="••••••••" required>
                    <button type="button" class="btn btn-toggle-password" onclick="togglePassword('login_password', 'icon_login_pass')">
                        <i class="bi bi-eye-slash" id="icon_login_pass"></i>
                    </button>
                </div>
            </div>
            
            <button type="submit" name="btn_login" class="btn-neon mb-3">ACCEDER AL SISTEMA</button>
            
            <button type="button" class="btn-outline-neon mb-3" data-bs-toggle="modal" data-bs-target="#modalFiltroAdmin">
                <i class="bi bi-person-plus-fill me-2"></i>Crear nuevo usuario
            </button>
            
            <div class="text-center">
                <a href="#" class="text-decoration-none small text-white-50" style="transition:0.3s" onmouseover="this.style.color='#38bdf8'" onmouseout="this.style.color='rgba(255,255,255,0.5)'" data-bs-toggle="modal" data-bs-target="#modalRecuperar">¿Olvidaste tu contraseña?</a>
            </div>
        </form>

        <?php if ($habilitar_demo_login): ?>
        <!-- ACCESO DEMO AUTOMÁTICO PARA MUESTRA -->
        <div class="demo-box">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="demo-title"><i class="bi bi-lightning-charge-fill text-warning me-1"></i>Acceso Rápido Demo</span>
                <span class="badge bg-dark text-info border border-info-subtle" style="font-size: 0.65rem;">1-CLICK</span>
            </div>
            <div class="row g-2">
                <div class="col-4">
                    <form action="index.php" method="POST" class="m-0">
                        <input type="hidden" name="demo_rol" value="administrador">
                        <button type="submit" name="btn_demo_login" class="btn btn-demo btn-demo-admin w-100" title="Ingreso automático como Administrador">
                            <i class="bi bi-shield-shaded text-danger fs-6"></i>
                            <span>Admin</span>
                        </button>
                    </form>
                </div>
                <div class="col-4">
                    <form action="index.php" method="POST" class="m-0">
                        <input type="hidden" name="demo_rol" value="tecnico">
                        <button type="submit" name="btn_demo_login" class="btn btn-demo btn-demo-tec w-100" title="Ingreso automático como Técnico TI">
                            <i class="bi bi-wrench-adjustable text-info fs-6"></i>
                            <span>Técnico</span>
                        </button>
                    </form>
                </div>
                <div class="col-4">
                    <form action="index.php" method="POST" class="m-0">
                        <input type="hidden" name="demo_rol" value="operario">
                        <button type="submit" name="btn_demo_login" class="btn btn-demo btn-demo-op w-100" title="Ingreso automático como Operario">
                            <i class="bi bi-person-workspace text-success fs-6"></i>
                            <span>Operario</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- MODAL CAMBIO CLAVE EXPIRADA -->
    <div class="modal fade" id="modalClaveExpirada" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background: #0f172a; border: 1px solid #f43f5e; border-radius: 25px; box-shadow: 0 0 40px rgba(244, 63, 94, 0.4);">
                <div class="modal-body p-5">
                    <div class="text-center mb-4">
                        <i class="bi bi-shield-exclamation text-danger" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">CLAVE CADUCADA</h4>
                        <p class="text-white-50 small">Su contraseña ha expirado (30 días de vigencia). Debe actualizarla obligatoriamente para poder ingresar al sistema.</p>
                    </div>

                    <?php if($error && $mostrar_modal_cambio_clave): ?>
                        <div class="status-alert alert-danger mb-4">
                            <i class="bi bi-exclamation-triangle-fill fs-5"></i> <?php echo $error; ?>
                        </div>
                    <?php endif; ?>
                    
                    <form action="index.php" method="POST" onsubmit="return validarPasswordFront(this.nueva_password_expirada.value)">
                        <div class="mb-3">
                            <label class="form-label small text-white-50 fw-bold ms-1">NUEVA CONTRASEÑA</label>
                            <div class="input-group">
                                <input type="password" name="nueva_password_expirada" id="exp_pass1" class="form-control border-end-0" placeholder="••••••••" required pattern="^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,16}$" title="Debe contener entre 8 y 16 caracteres, al menos una mayúscula, una minúscula, un número y un carácter especial.">
                                <button type="button" class="btn btn-toggle-password" onclick="togglePassword('exp_pass1', 'icon_exp1')">
                                    <i class="bi bi-eye-slash" id="icon_exp1"></i>
                                </button>
                            </div>
                            <small class="d-block mt-1 fw-bold" style="color: #eab308; font-size: 0.72rem;">Mín. 8–16 caps, 1 mayúscula, 1 minúscula, 1 número y 1 especial.</small>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small text-white-50 fw-bold ms-1">CONFIRMAR NUEVA CONTRASEÑA</label>
                            <div class="input-group">
                                <input type="password" name="confirmar_password_expirada" id="exp_pass2" class="form-control border-end-0" placeholder="••••••••" required>
                                <button type="button" class="btn btn-toggle-password" onclick="togglePassword('exp_pass2', 'icon_exp2')">
                                    <i class="bi bi-eye-slash" id="icon_exp2"></i>
                                </button>
                            </div>
                        </div>
                        <button type="submit" name="btn_cambiar_clave_expirada" class="btn btn-danger w-100 py-3 fw-bold" style="border-radius: 14px; text-transform:uppercase; letter-spacing:1px;">Actualizar e Ingresar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL AUTENTICACIÓN ADMIN -->
    <div class="modal fade" id="modalFiltroAdmin" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background: #0f172a; border: 1px solid #f43f5e; border-radius: 25px; box-shadow: 0 0 40px rgba(244, 63, 94, 0.3);">
                <div class="modal-body p-5">
                    <div class="text-center mb-4">
                        <i class="bi bi-shield-lock-fill text-danger" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">CONTROL DE ACCESO</h4>
                        <p class="text-white-50 small">Esta acción requiere elevación de privilegios. Autentique credenciales de Administrador.</p>
                    </div>
                    
                    <form action="index.php" method="POST">
                        <div class="mb-3">
                            <label class="form-label small text-white-50 fw-bold ms-1">USUARIO ADMINISTRADOR</label>
                            <input type="text" name="admin_usuario" class="form-control text-center" placeholder="ID de Administrador" required>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small text-white-50 fw-bold ms-1">CONTRASEÑA DE CONFIRMACIÓN</label>
                            <div class="input-group">
                                <input type="password" name="admin_password" id="admin_pass" class="form-control text-center border-end-0" placeholder="••••••••" required>
                                <button type="button" class="btn btn-toggle-password" onclick="togglePassword('admin_pass', 'icon_admin_pass')">
                                    <i class="bi bi-eye-slash" id="icon_admin_pass"></i>
                                </button>
                            </div>
                        </div>
                        <button type="submit" name="btn_verificar_admin" class="btn btn-danger w-100 py-3 fw-bold" style="border-radius: 14px; text-transform:uppercase; letter-spacing:1px;">Validar Privilegios</button>
                    </form>

                    <?php if ($habilitar_demo_login): ?>
                    <div class="demo-box mt-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="demo-title"><i class="bi bi-lightning-charge-fill text-warning me-1"></i>Acceso Rápido Demo</span>
                            <span class="badge bg-dark text-info border border-info-subtle" style="font-size: 0.65rem;">1-CLICK</span>
                        </div>
                        <form action="index.php" method="POST" class="m-0">
                            <button type="submit" name="btn_demo_verificar_admin" class="btn btn-demo btn-demo-admin w-100 py-2 flex-row justify-content-center gap-2" title="Validar automáticamente con cuenta demo de Administrador">
                                <i class="bi bi-shield-shaded text-danger fs-6"></i>
                                <span>Ingresar con Demo Administrador</span>
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL REGISTRO DE USUARIO -->
    <div class="modal fade" id="modalRegistro" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content" style="background: #0f172a; border: 1px solid var(--neon-blue); border-radius: 25px; box-shadow: 0 0 40px rgba(56, 189, 248, 0.4);">
                <div class="modal-body p-5">
                    
                    <div class="d-flex justify-content-end gap-2 mb-3">
                        <button type="button" class="btn btn-sm btn-outline-warning fw-bold px-3" style="border-radius: 10px;" data-bs-toggle="modal" data-bs-target="#modalBuscarEditar" data-bs-dismiss="modal">
                            <i class="bi bi-pencil-square me-1"></i> Modificar Usuario
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3" style="border-radius: 10px;" data-bs-toggle="modal" data-bs-target="#modalBajaUsuario" data-bs-dismiss="modal">
                            <i class="bi bi-person-x-fill me-1"></i> Dar de Baja
                        </button>
                    </div>

                    <div class="text-center mb-4">
                        <i class="bi bi-person-gear text-info" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">ALTA DE NUEVO USUARIO</h4>
                        <p class="text-white-50 small">Complete los campos de identidad solicitados para el registro en la infraestructura.</p>
                    </div>

                    <?php if($error && $mostrar_modal_registro): ?>
                        <div class="status-alert alert-danger mb-4">
                            <i class="bi bi-exclamation-triangle-fill fs-5"></i> <?php echo $error; ?>
                        </div>
                    <?php endif; ?>

                    <?php if($success && $mostrar_modal_registro): ?>
                        <div class="status-alert alert-success mb-4">
                            <i class="bi bi-shield-check fs-5"></i> <?php echo $success; ?>
                        </div>
                    <?php endif; ?>
                    
                    <form action="index.php" method="POST" enctype="multipart/form-data" onsubmit="return validarPasswordFront(this.nueva_password.value)">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">NOMBRE Y APELLIDO completo</label>
                                <input type="text" name="nombre_completo" class="form-control" placeholder="Ej: Alan Rodrigo Abalos" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">USUARIO (ID de Acceso)</label>
                                <input type="text" name="nuevo_usuario" class="form-control" placeholder="Ej: alan_sys" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">CORREO ELECTRÓNICO</label>
                                <input type="email" name="email" class="form-control" placeholder="correo@dominio.com" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">DOCUMENTO (DNI)</label>
                                <input type="text" name="dni" class="form-control" placeholder="Ej: 35123456" required>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">ÁREA / DEPARTAMENTO</label>
                                <select name="area" class="form-select" required>
                                    <option value="" disabled selected>Seleccione un área...</option>
                                    <?php echo $opciones_sectores; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">ROL DEL SISTEMA</label>
                                <select name="rol" class="form-select" required>
                                    <option value="administrador">Administrador Global</option>
                                    <option value="operativo">Operativo</option>
                                    <option value="tecnico">Técnico TI</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">CONTRASEÑA ASIGNADA</label>
                                <div class="input-group">
                                    <input type="password" name="nueva_password" id="reg_password" class="form-control border-end-0" placeholder="••••••••" required pattern="^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,16}$" title="Debe tener entre 8 y 16 caracteres, al menos una mayúscula, una minúscula, un número y un carácter especial.">
                                    <button type="button" class="btn btn-toggle-password" onclick="togglePassword('reg_password', 'icon_reg_pass')">
                                        <i class="bi bi-eye-slash" id="icon_reg_pass"></i>
                                    </button>
                                </div>
                                <small class="d-block mt-1 fw-bold" style="color: #eab308; font-size: 0.72rem;">Mín. 8–16 caps, 1 mayúscula, 1 minúscula, 1 número y 1 especial.</small>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">FOTO DE PERFIL (OPCIONAL)</label>
                                <input type="file" name="foto_perfil" class="form-control" accept="image/*">
                            </div>
                        </div>
                        
                        <div class="d-flex gap-3 mt-2">
                            <button type="button" class="btn btn-secondary w-50 py-3 fw-bold" data-bs-dismiss="modal" style="border-radius: 14px;">Cancelar</button>
                            <button type="submit" name="btn_registrar_usuario" class="btn btn-info w-50 py-3 fw-bold" style="border-radius: 14px; background: var(--neon-blue); color: var(--deep-space); border: none;">Guardar en Red</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL BAJA USUARIO -->
    <div class="modal fade" id="modalBajaUsuario" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background: #0f172a; border: 1px solid var(--neon-red); border-radius: 25px; box-shadow: 0 0 40px rgba(244, 63, 94, 0.4);">
                <div class="modal-body p-5">
                    <div class="text-center mb-4">
                        <i class="bi bi-person-dash-fill text-danger" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">BAJA DE USUARIO</h4>
                        <p class="text-white-50 small">Busque la identidad del nodo que desea desvincular del sistema global.</p>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small text-white-50 fw-bold">BUSCADOR DE ENTIDADES</label>
                        <div class="input-group">
                            <span class="input-group-text bg-transparent border-0 text-white-50"><i class="bi bi-search"></i></span>
                            <input type="text" id="inputBuscarBaja" class="form-control text-center" placeholder="Ingrese ID, nombre, DNI, rol o área...">
                        </div>
                        <ul id="listaResultadosBaja" class="search-results-list mt-2 d-none"></ul>
                    </div>

                    <form action="index.php" method="POST" id="formConfirmarBaja" class="d-none text-center">
                        <input type="hidden" name="id_baja" id="idBajaTarget">
                        <div class="alert alert-dark border-danger bg-opacity-25 text-white p-3 mb-4" style="border-radius:14px;">
                            <p class="small text-white-50 mb-1">Confirmar baja crítica para la entidad:</p>
                            <h5 id="textTargetBaja" class="text-danger fw-bold mb-0"></h5>
                        </div>
                        <div class="d-flex gap-3">
                            <button type="button" class="btn btn-secondary w-50 py-3 fw-bold" style="border-radius: 14px;" data-bs-toggle="modal" data-bs-target="#modalRegistro" data-bs-dismiss="modal">Volver</button>
                            <button type="submit" name="btn_baja_usuario" class="btn btn-danger w-50 py-3 fw-bold" style="border-radius: 14px;">Confirmar Baja</button>
                        </div>
                    </form>
                    
                    <div id="btnVolverBajaDefault" class="text-center">
                        <button type="button" class="btn btn-outline-secondary btn-sm px-4" style="border-radius: 10px;" data-bs-toggle="modal" data-bs-target="#modalRegistro" data-bs-dismiss="modal">Volver al Panel de Alta</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL BUSCAR PARA EDITAR -->
    <div class="modal fade" id="modalBuscarEditar" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background: #0f172a; border: 1px solid var(--neon-yellow); border-radius: 25px; box-shadow: 0 0 40px rgba(234, 179, 8, 0.4);">
                <div class="modal-body p-5">
                    <div class="text-center mb-4">
                        <i class="bi bi-search-heart text-warning" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">BUSCADOR PARA MODIFICACIÓN</h4>
                        <p class="text-white-50 small">Localice el registro ingresando el ID de Acceso, Correo Electrónico o número de DNI exacto.</p>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small text-white-50 fw-bold">CRITERIO DE BÚSQUEDA</label>
                        <div class="input-group">
                            <span class="input-group-text bg-transparent border-0 text-white-50"><i class="bi bi-search"></i></span>
                            <input type="text" id="inputBuscarEditar" class="form-control text-center" placeholder="Ingrese ID, nombre, DNI, rol o área...">
                        </div>
                        <ul id="listaResultadosEditar" class="search-results-list mt-2 d-none"></ul>
                    </div>

                    <form action="index.php" method="POST" id="formConfirmarEditar" class="d-none">
                        <input type="hidden" name="busqueda_editar" id="idEditarTarget">
                        <input type="hidden" name="btn_buscar_editar" value="1">
                    </form>

                    <div class="text-center">
                        <button type="button" class="btn btn-secondary w-100 py-3 fw-bold" style="border-radius: 14px;" data-bs-toggle="modal" data-bs-target="#modalRegistro" data-bs-dismiss="modal">Volver</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL EDITAR USUARIO -->
    <?php if ($mostrar_modal_editar && $usuario_a_editar): ?>
    <div class="modal fade" id="modalEditarUsuario" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content" style="background: #0f172a; border: 1px solid var(--neon-yellow); border-radius: 25px; box-shadow: 0 0 40px rgba(234, 179, 8, 0.4);">
                <div class="modal-body p-5">
                    <div class="text-center mb-4">
                        <i class="bi bi-pencil-square text-warning" style="font-size: 3.5rem;"></i>
                        <h4 class="text-white fw-bold mt-2">EDITAR MATRIZ DE IDENTIDAD</h4>
                        <p class="text-white-50 small">Modifique los campos correspondientes. Deje la contraseña en blanco si prefiere conservar la actual.</p>
                    </div>

                    <?php if($error): ?>
                        <div class="status-alert alert-danger mb-4">
                            <i class="bi bi-exclamation-triangle-fill fs-5"></i> <?php echo $error; ?>
                        </div>
                    <?php endif; ?>
                    
                    <form action="index.php" method="POST" enctype="multipart/form-data" onsubmit="return (this.nueva_password.value === '' || validarPasswordFront(this.nueva_password.value))">
                        <input type="hidden" name="id_editar" value="<?php echo $usuario_a_editar['id']; ?>">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">NOMBRE Y APELLIDO completo</label>
                                <input type="text" name="nombre_completo" class="form-control" value="<?php echo htmlspecialchars($usuario_a_editar['nombre_completo']); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">USUARIO (ID de Acceso)</label>
                                <input type="text" name="nuevo_usuario" class="form-control" value="<?php echo htmlspecialchars($usuario_a_editar['usuario']); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">CORREO ELECTRÓNICO</label>
                                <input type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($usuario_a_editar['email']); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small text-white-50 fw-bold">DOCUMENTO (DNI)</label>
                                <input type="text" name="dni" class="form-control" value="<?php echo htmlspecialchars($usuario_a_editar['dni']); ?>" required>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">ÁREA / DEPARTAMENTO</label>
                                <select name="area" class="form-select" required>
                                    <option value="" disabled>Seleccione un área...</option>
                                    <?php 
                                    $res_areas_edit = $conexion->query("SELECT DISTINCT area FROM usuarios WHERE area IS NOT NULL AND area != '' ORDER BY area ASC");
                                    while($ar_ed = $res_areas_edit->fetch_assoc()){
                                        $sel = ($usuario_a_editar['area'] == $ar_ed['area']) ? 'selected' : '';
                                        echo "<option value='".htmlspecialchars($ar_ed['area'], ENT_QUOTES)."' {$sel}>".htmlspecialchars($ar_ed['area'], ENT_QUOTES)."</option>";
                                    }
                                    ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">ROL DEL SISTEMA</label>
                                <select name="rol" class="form-select" required>
                                    <option value="administrador" <?php echo ($usuario_a_editar['rol'] == 'admin' || $usuario_a_editar['rol'] == 'administrador') ? 'selected' : ''; ?>>Administrador Global</option>
                                    <option value="operativo" <?php echo ($usuario_a_editar['rol'] == 'operativo' || $usuario_a_editar['rol'] == 'usuario') ? 'selected' : ''; ?>>Operativo</option>
                                    <option value="tecnico" <?php echo ($usuario_a_editar['rol'] == 'tecnico') ? 'selected' : ''; ?>>Técnico TI</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">ASIGNAR NUEVA CONTRASEÑA (OPCIONAL)</label>
                                <div class="input-group">
                                    <input type="password" name="nueva_password" id="edit_password" class="form-control border-end-0" placeholder="Dejar en blanco para no modificar" pattern="^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,16}$" title="Debe tener entre 8 y 16 caracteres, al menos una mayúscula, una minúscula, un número y un carácter especial.">
                                    <button type="button" class="btn btn-toggle-password" onclick="togglePassword('edit_password', 'icon_edit_pass')">
                                        <i class="bi bi-eye-slash" id="icon_edit_pass"></i>
                                    </button>
                                </div>
                                <small class="d-block mt-1 fw-bold" style="color: #eab308; font-size: 0.72rem;">Mín. 8–16 caps, 1 mayúscula, 1 minúscula, 1 número y 1 especial.</small>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label class="form-label small text-white-50 fw-bold">CAMBIAR FOTO DE PERFIL (OPCIONAL)</label>
                                <input type="file" name="foto_perfil" class="form-control" accept="image/*">
                            </div>
                        </div>
                        
                        <div class="d-flex gap-3 mt-2">
                            <button type="button" class="btn btn-secondary w-50 py-3 fw-bold" data-bs-dismiss="modal" style="border-radius: 14px;">Cancelar</button>
                            <button type="submit" name="btn_actualizar_usuario" class="btn btn-warning w-50 py-3 fw-bold text-dark" style="border-radius: 14px;">Actualizar Registro</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- MODAL RECUPERAR -->
    <div class="modal fade" id="modalRecuperar" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background: #0f172a; border: 1px solid var(--neon-blue); border-radius: 25px; box-shadow: 0 0 40px rgba(56, 189, 248, 0.4);">
                <div class="modal-body p-5 text-center">
                    <div class="mb-4">
                        <i class="bi bi-envelope-at text-info" style="font-size: 3.5rem;"></i>
                    </div>
                    <h4 class="text-white fw-bold mb-3">RECUPERAR IDENTIDAD</h4>
                    <p class="text-white-50 small mb-4">Se enviará un paquete de datos con el enlace de recuperación a su casilla corporativa.</p>
                    
                    <form action="index.php" method="POST">
                        <input type="email" name="email_recuperacion" class="form-control mb-4 text-center py-3" placeholder="email@dominio.com" required style="border-radius: 15px;">
                        <button type="submit" name="btn_recuperar" class="btn btn-info w-100 py-3 fw-bold shadow-sm" style="border-radius: 15px;">INICIAR TRANSFERENCIA</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- BOT TERMINAL DE AYUDA -->
    <div class="support-bot-trigger" onclick="toggleBot()">
        <i class="bi bi-headset"></i>
    </div>

    <div id="chatBot">
        <div class="bot-header">
            <span>TERMINAL DE AYUDA</span>
            <i class="bi bi-x-lg" style="cursor:pointer" onclick="toggleBot()"></i>
        </div>
        <div class="p-4" style="color: #475569;">
            <div id="botPaso1">
                <p class="small mb-2 fw-bold" style="color: #0f172a;">¿En qué podemos ayudarte?</p>
                <p class="text-muted style-sm mb-3" style="font-size: 0.8rem;">Escribe a continuación tu consulta o la falla detectada:</p>
                <textarea id="botComentario" class="form-control form-control-sm mb-3" rows="3" placeholder="Escribe tu mensaje aquí..." style="background: #f1f5f9; color: black; border: 1px solid #cbd5e1; border-radius: 10px; resize: none;"></textarea>
                <button type="button" onclick="irAPaso2Bot()" class="btn btn-dark w-100 fw-bold" style="border-radius: 10px;">ENVIAR MENSAJE</button>
            </div>

            <div id="botPaso2" class="d-none">
                <p class="small mb-2 fw-bold" style="color: #0f172a;">Correo de contacto</p>
                <p class="text-muted style-sm mb-3" style="font-size: 0.8rem;">Ingresa la casilla de e-mail donde deseas recibir nuestra respuesta:</p>
                <input type="email" id="botEmail" class="form-control form-control-sm mb-3" placeholder="tu-correo@dominio.com" style="background: #f1f5f9; color: black; border: 1px solid #cbd5e1; border-radius: 10px;">
                <div class="d-flex gap-2">
                    <button type="button" onclick="volverAPaso1Bot()" class="btn btn-outline-secondary btn-sm w-30" style="border-radius: 8px;">Atrás</button>
                    <button type="button" id="btnEnviarBot" onclick="finalizarReporteBot()" class="btn btn-dark btn-sm w-70 fw-bold" style="border-radius: 8px;">CONFIRMAR Y ENVIAR</button>
                </div>
            </div>

            <div id="botPaso3" class="d-none text-center py-3">
                <i class="bi bi-check-circle-fill text-success" style="font-size: 2.5rem;"></i>
                <h6 class="fw-bold mt-2 mb-1" style="color: #0f172a;">¡Reporte Enviado!</h6>
                <p class="small text-muted mb-3">Recibirás una respuesta a la brevedad en tu correo electrónico.</p>
                <button type="button" onclick="toggleBot()" class="btn btn-sm btn-outline-dark px-4" style="border-radius: 8px;">Cerrar</button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function togglePassword(idInput, idIcono) {
            const input = document.getElementById(idInput);
            const icono = document.getElementById(idIcono);
            if (input.type === "password") {
                input.type = "text";
                icono.classList.remove("bi-eye-slash");
                icono.classList.add("bi-eye");
            } else {
                input.type = "password";
                icono.classList.remove("bi-eye");
                icono.classList.add("bi-eye-slash");
            }
        }

        function validarPasswordFront(password) {
            const regex = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,16}$/;
            if (!regex.test(password)) {
                alert("La contraseña debe tener de 8 a 16 caracteres e incluir al menos:\n- Una letra mayúscula\n- Una letra minúscula\n- Un número\n- Un carácter especial (!@#$%^&* y similares)");
                return false;
            }
            return true;
        }

        function toggleBot() {
            const bot = document.getElementById('chatBot');
            if(bot.style.display === 'block') {
                bot.style.display = 'none';
            } else {
                bot.style.display = 'block';
                resetearBot();
            }
        }

        function irAPaso2Bot() {
            const txt = document.getElementById('botComentario').value.trim();
            if (txt === '') {
                alert('Por favor, escribe un comentario o mensaje antes de continuar.');
                return;
            }
            document.getElementById('botPaso1').classList.add('d-none');
            document.getElementById('botPaso2').classList.remove('d-none');
        }

        function volverAPaso1Bot() {
            document.getElementById('botPaso2').classList.add('d-none');
            document.getElementById('botPaso1').classList.remove('d-none');
        }

        function finalizarReporteBot() {
            const txt = document.getElementById('botComentario').value.trim();
            const email = document.getElementById('botEmail').value.trim();
            
            if (email === '' || !email.includes('@')) {
                alert('Por favor, ingresa un correo electrónico válido para recibir la respuesta.');
                return;
            }

            const btnEnviar = document.getElementById('btnEnviarBot');
            btnEnviar.disabled = true;
            btnEnviar.innerText = 'Enviando...';

            const loadingOverlay = document.getElementById('global-loading-overlay');
            document.getElementById('loading-text').innerText = 'ENVIANDO MENSAJE...';
            loadingOverlay.style.display = 'flex';

            const formData = new FormData();
            formData.append('comentario', txt);
            formData.append('email', email);

            fetch('index.php?action=enviar_consulta_bot', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                loadingOverlay.style.display = 'none';
                btnEnviar.disabled = false;
                btnEnviar.innerText = 'CONFIRMAR Y ENVIAR';

                if (data.success) {
                    document.getElementById('botPaso2').classList.add('d-none');
                    document.getElementById('botPaso3').classList.remove('d-none');
                } else {
                    alert(data.message || 'Error al enviar la consulta. Intente nuevamente.');
                }
            })
            .catch(err => {
                loadingOverlay.style.display = 'none';
                btnEnviar.disabled = false;
                btnEnviar.innerText = 'CONFIRMAR Y ENVIAR';
                alert('Error al conectar con el servidor.');
            });
        }

        function resetearBot() {
            document.getElementById('botComentario').value = '';
            document.getElementById('botEmail').value = '';
            document.getElementById('botPaso1').classList.remove('d-none');
            document.getElementById('botPaso2').classList.add('d-none');
            document.getElementById('botPaso3').classList.add('d-none');
        }

        document.addEventListener("DOMContentLoaded", function() {
            const todosLosFormularios = document.querySelectorAll('form');
            todosLosFormularios.forEach(form => {
                form.addEventListener('submit', function(e) {
                    const loadingOverlay = document.getElementById('global-loading-overlay');
                    document.getElementById('loading-text').innerText = 'PROCESANDO SOLICITUD...';
                    loadingOverlay.style.display = 'flex';
                });
            });

            <?php if ($mostrar_modal_cambio_clave): ?>
                var modalClave = new bootstrap.Modal(document.getElementById('modalClaveExpirada'));
                modalClave.show();
            <?php endif; ?>

            <?php if ($mostrar_modal_registro): ?>
                var modalRegistro = new bootstrap.Modal(document.getElementById('modalRegistro'));
                modalRegistro.show();
            <?php endif; ?>

            <?php if ($mostrar_modal_editar && $usuario_a_editar): ?>
                var modalEditar = new bootstrap.Modal(document.getElementById('modalEditarUsuario'));
                modalEditar.show();
            <?php endif; ?>

            <?php if ($mostrar_modal_baja): ?>
                var modalBaja = new bootstrap.Modal(document.getElementById('modalBajaUsuario'));
                modalBaja.show();
            <?php endif; ?>

            const inputBuscarBaja = document.getElementById('inputBuscarBaja');
            const listaResultadosBaja = document.getElementById('listaResultadosBaja');
            const formConfirmarBaja = document.getElementById('formConfirmarBaja');
            const idBajaTarget = document.getElementById('idBajaTarget');
            const textTargetBaja = document.getElementById('textTargetBaja');
            const btnVolverBajaDefault = document.getElementById('btnVolverBajaDefault');

            if (inputBuscarBaja) {
                inputBuscarBaja.addEventListener('input', function() {
                    let valor = this.value.trim();
                    if (valor.length < 1) {
                        listaResultadosBaja.classList.add('d-none');
                        formConfirmarBaja.classList.add('d-none');
                        btnVolverBajaDefault.classList.remove('d-none');
                        return;
                    }

                    fetch(`index.php?action=buscar_nodo_baja&term=${encodeURIComponent(valor)}`)
                        .then(response => response.json())
                        .then(data => {
                            listaResultadosBaja.innerHTML = '';
                            if (data.length > 0) {
                                listaResultadosBaja.classList.remove('d-none');
                                data.forEach(u => {
                                    let li = document.createElement('li');
                                    li.innerHTML = `<i class="bi bi-person-fill text-danger me-2"></i>ID: <strong>${u.id}</strong> | <strong>${u.nombre_completo}</strong> (${u.usuario})<br><small class="text-white-50 ms-4">DNI: ${u.dni} | Rol: ${u.rol} | Área: ${u.area}</small>`;
                                    li.addEventListener('click', function() {
                                        idBajaTarget.value = u.id;
                                        textTargetBaja.innerText = `${u.nombre_completo} [${u.usuario}]`;
                                        
                                        formConfirmarBaja.classList.remove('d-none');
                                        listaResultadosBaja.classList.add('d-none');
                                        btnVolverBajaDefault.classList.add('d-none');
                                    });
                                    listaResultadosBaja.appendChild(li);
                                });
                            } else {
                                listaResultadosBaja.classList.remove('d-none');
                                listaResultadosBaja.innerHTML = '<li class="text-muted text-center py-2 small">Ninguna coincidencia en el servidor.</li>';
                            }
                        });
                });
            }

            const inputBuscarEditar = document.getElementById('inputBuscarEditar');
            const listaResultadosEditar = document.getElementById('listaResultadosEditar');
            const formConfirmarEditar = document.getElementById('formConfirmarEditar');
            const idEditarTarget = document.getElementById('idEditarTarget');

            if (inputBuscarEditar) {
                inputBuscarEditar.addEventListener('input', function() {
                    let valor = this.value.trim();
                    if (valor.length < 1) {
                        listaResultadosEditar.classList.add('d-none');
                        return;
                    }

                    fetch(`index.php?action=buscar_nodo_editar&term=${encodeURIComponent(valor)}`)
                        .then(response => response.json())
                        .then(data => {
                            listaResultadosEditar.innerHTML = '';
                            if (data.length > 0) {
                                listaResultadosEditar.classList.remove('d-none');
                                data.forEach(u => {
                                    let li = document.createElement('li');
                                    li.innerHTML = `<i class="bi bi-pencil-fill text-warning me-2"></i>ID: <strong>${u.id}</strong> | <strong>${u.nombre_completo}</strong> (${u.usuario})<br><small class="text-white-50 ms-4">DNI: ${u.dni} | Rol: ${u.rol} | Área: ${u.area}</small>`;
                                    li.addEventListener('click', function() {
                                        idEditarTarget.value = u.id;
                                        listaResultadosEditar.classList.add('d-none');
                                        
                                        const loadingOverlay = document.getElementById('global-loading-overlay');
                                        document.getElementById('loading-text').innerText = 'CARGANDO REGISTRO...';
                                        loadingOverlay.style.display = 'flex';

                                        formConfirmarEditar.submit();
                                    });
                                    listaResultadosEditar.appendChild(li);
                                });
                            } else {
                                listaResultadosEditar.classList.remove('d-none');
                                listaResultadosEditar.innerHTML = '<li class="text-muted text-center py-2 small">Ninguna coincidencia en el servidor.</li>';
                            }
                        });
                });
            }
        });
    </script>
</body>
</html>
