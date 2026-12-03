<?php
/**
 * Crea el usuario WordPress que falta a los miembros SWPM activos.
 * Funciona por WEB y por WP-CLI.
 *
 * WEB: subir a la raíz de WordPress (junto a wp-load.php) o a /scripts/, abrir la URL
 *      con sesión de ADMINISTRADOR de WordPress, pulsar "Crear usuarios". Por defecto
 *      solo muestra la simulación. BORRAR EL ARCHIVO DEL SERVIDOR AL TERMINAR.
 *      Ej.: https://www.micro-immunotherapy.com/scripts/rw-create-missing-wp-users.php
 *
 * CLI: php wp-cli.phar eval-file scripts/rw-create-missing-wp-users.php [apply]
 *
 * Reutiliza rw_swpm_sync_member_to_wc() (mu-plugins/rw-swpm-sync.php): crea el usuario
 * (rol subscriber, mismo hash de contraseña que en SWPM, sin enviar emails) y copia los
 * datos de facturación a WooCommerce. Solo miembros 'active' con email válido y sin
 * usuario WP con ese email ni con ese login (esos se listan como omitidos).
 */

$rw_is_cli = defined( 'WP_CLI' ) && WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
    // Ejecución web directa: cargar WordPress.
    $rw_root = is_file( __DIR__ . '/wp-load.php' ) ? __DIR__ : dirname( __DIR__ );
    if ( ! is_file( $rw_root . '/wp-load.php' ) ) {
        http_response_code( 500 );
        exit( 'wp-load.php no encontrado.' );
    }
    require_once $rw_root . '/wp-load.php';
}

/** Salida: texto en CLI, HTML escapado en web. */
function rw_cmu_out( $msg, $level = 'log' ) {
    global $rw_cmu_lines; // Con wp eval-file el script corre dentro de una función: no usar variables globales para el modo.
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        'warning' === $level ? WP_CLI::warning( $msg ) : WP_CLI::log( $msg );
        return;
    }
    $rw_cmu_lines[] = array( $level, $msg );
}

/** Calcula qué miembros hay que crear y cuáles se omiten. */
function rw_cmu_collect() {
    global $wpdb;
    $members = $wpdb->get_results(
        "SELECT member_id, user_name, email FROM {$wpdb->prefix}swpm_members_tbl
         WHERE account_state = 'active' ORDER BY member_id",
        ARRAY_A
    );
    $todo = $skipped = array();
    foreach ( $members as $m ) {
        $email = trim( (string) $m['email'] );
        if ( '' === $email || ! is_email( $email ) ) {
            $skipped[] = array( $m, 'email vacío o inválido' );
        } elseif ( email_exists( $email ) ) {
            continue; // Ya tiene usuario WP.
        } elseif ( username_exists( $m['user_name'] ) ) {
            $skipped[] = array( $m, 'login ya usado en WP con otro email' );
        } else {
            $todo[] = $m;
        }
    }
    return array( $todo, $skipped );
}

/** Ejecuta (o simula) la creación. */
function rw_cmu_run( $apply ) {
    if ( ! function_exists( 'rw_swpm_sync_member_to_wc' ) ) {
        rw_cmu_out( 'Falta mu-plugins/rw-swpm-sync.php', 'warning' );
        return array( 0, 0 );
    }
    list( $todo, $skipped ) = rw_cmu_collect();
    rw_cmu_out( sprintf( '%s: %d por crear, %d omitidos.', $apply ? 'APLICANDO' : 'SIMULACIÓN', count( $todo ), count( $skipped ) ) );
    foreach ( $skipped as $s ) {
        rw_cmu_out( sprintf( 'Omitido #%d | %s | %s | %s', $s[0]['member_id'], $s[0]['user_name'], $s[0]['email'], $s[1] ), 'warning' );
    }
    $ok = $fail = 0;
    foreach ( $todo as $m ) {
        if ( ! $apply ) {
            rw_cmu_out( sprintf( 'Crearía: #%d %s <%s>', $m['member_id'], $m['user_name'], $m['email'] ) );
            continue;
        }
        rw_swpm_sync_member_to_wc( (int) $m['member_id'] );
        $u = get_user_by( 'email', $m['email'] );
        if ( $u ) {
            $ok++;
            rw_cmu_out( sprintf( 'OK #%d %s → WP ID %d', $m['member_id'], $m['user_name'], $u->ID ) );
        } else {
            $fail++;
            rw_cmu_out( sprintf( 'FALLO #%d %s <%s> (revisa debug.log)', $m['member_id'], $m['user_name'], $m['email'] ), 'warning' );
        }
    }
    return array( $ok, $fail );
}

/* ------------------------------- CLI ------------------------------------ */
if ( $rw_is_cli ) {
    $apply = isset( $args[0] ) && 'apply' === $args[0];
    list( $ok, $fail ) = rw_cmu_run( $apply );
    if ( $apply ) {
        WP_CLI::success( "Creados: $ok. Fallos: $fail." );
    }
    return;
}

/* ------------------------------- WEB ------------------------------------ */
nocache_headers();
header( 'X-Robots-Tag: noindex, nofollow' );
header( 'Content-Type: text/html; charset=utf-8' );

// Solo administradores de WordPress con sesión iniciada.
if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'create_users' ) ) {
    http_response_code( 403 );
    exit( 'Acceso denegado. Inicia sesión como administrador de WordPress (wp-admin) y vuelve a abrir esta URL.' );
}

$rw_cmu_lines = array();
$action       = 'rw_create_missing_wp_users';
$apply        = false;

if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
    // Crear: solo por POST con nonce válido.
    if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $action ) ) {
        http_response_code( 403 );
        exit( 'Nonce inválido. Recarga la página e inténtalo de nuevo.' );
    }
    $apply = true;
}

@set_time_limit( 300 );
list( $ok, $fail ) = rw_cmu_run( $apply );
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">
<title>Crear usuarios WP que faltan</title>
<style>body{font:14px/1.5 system-ui,sans-serif;max-width:900px;margin:30px auto;padding:0 15px}
li.warning{color:#b45309}pre{background:#f4f4f4;padding:10px}button{padding:8px 16px;font-size:15px;cursor:pointer}</style>
</head><body>
<h1>Miembros SWPM sin usuario WordPress</h1>
<ul>
<?php foreach ( $rw_cmu_lines as $l ) : ?>
    <li class="<?php echo esc_attr( $l[0] ); ?>"><?php echo esc_html( $l[1] ); ?></li>
<?php endforeach; ?>
</ul>
<?php if ( $apply ) : ?>
    <p><strong>Hecho. Creados: <?php echo (int) $ok; ?>. Fallos: <?php echo (int) $fail; ?>.</strong> Borra este archivo del servidor.</p>
<?php else : ?>
    <p>Esto es solo una simulación; no se ha escrito nada. Haz copia de la BBDD antes de continuar.</p>
    <form method="post" onsubmit="return confirm('¿Crear los usuarios WP indicados arriba?');">
        <?php wp_nonce_field( $action ); ?>
        <button type="submit">Crear usuarios</button>
    </form>
<?php endif; ?>
</body></html>
