<?php
/**
 * Crea el usuario WordPress que falta a los miembros SWPM activos.
 *
 * Uso (desde la raíz de WordPress):
 *   php wp-cli.phar eval-file scripts/rw-create-missing-wp-users.php            # simulación (no escribe nada)
 *   php wp-cli.phar eval-file scripts/rw-create-missing-wp-users.php apply      # crea los usuarios
 *
 * Reutiliza rw_swpm_sync_member_to_wc() (mu-plugins/rw-swpm-sync.php): crea el usuario
 * (rol subscriber, misma contraseña/hash que en SWPM, sin enviar emails) y copia los
 * datos de facturación a WooCommerce. Solo miembros con account_state = 'active',
 * email válido y sin usuario WP con ese email ni con ese login (esos se listan aparte).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
if ( ! function_exists( 'rw_swpm_sync_member_to_wc' ) ) {
    WP_CLI::error( 'Falta mu-plugins/rw-swpm-sync.php' );
}

global $wpdb;
$apply = isset( $args[0] ) && 'apply' === $args[0];

$members = $wpdb->get_results(
    "SELECT member_id, user_name, email, account_state FROM {$wpdb->prefix}swpm_members_tbl
     WHERE account_state = 'active' ORDER BY member_id",
    ARRAY_A
);

$todo = $skipped = array();
foreach ( $members as $m ) {
    $email = trim( (string) $m['email'] );
    if ( '' === $email || ! is_email( $email ) ) {
        $skipped[] = array( $m['member_id'], $m['user_name'], $email, 'email vacio o invalido' );
    } elseif ( email_exists( $email ) ) {
        continue; // Ya tiene usuario WP.
    } elseif ( username_exists( $m['user_name'] ) ) {
        $skipped[] = array( $m['member_id'], $m['user_name'], $email, 'login ya usado en WP con otro email' );
    } else {
        $todo[] = $m;
    }
}

WP_CLI::log( sprintf( '%s: %d por crear, %d omitidos.', $apply ? 'APLICANDO' : 'SIMULACION', count( $todo ), count( $skipped ) ) );
foreach ( $skipped as $s ) {
    WP_CLI::warning( 'Omitido #' . implode( ' | ', $s ) );
}

$ok = $fail = 0;
foreach ( $todo as $m ) {
    if ( ! $apply ) {
        WP_CLI::log( sprintf( 'Crearia: #%d %s <%s>', $m['member_id'], $m['user_name'], $m['email'] ) );
        continue;
    }
    rw_swpm_sync_member_to_wc( (int) $m['member_id'] );
    $u = get_user_by( 'email', $m['email'] );
    if ( $u ) {
        $ok++;
        WP_CLI::log( sprintf( 'OK #%d %s -> WP ID %d', $m['member_id'], $m['user_name'], $u->ID ) );
    } else {
        $fail++;
        WP_CLI::warning( sprintf( 'FALLO #%d %s <%s> (revisa debug.log)', $m['member_id'], $m['user_name'], $m['email'] ) );
    }
}
if ( $apply ) {
    WP_CLI::success( "Creados: $ok. Fallos: $fail." );
}
