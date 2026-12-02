<?php
/**
 * Plugin Name: SWPM - Flujo de login unificado
 * Description: Deja a Simple Membership como único sistema de login/cuenta:
 *              (1) el login de SWPM respeta swpm_redirect_to;
 *              (2) cabecera (tema Basel): "Login / Register", "My Account" y
 *                  "Logout" apuntan a SWPM y desaparece el panel de login de WooCommerce;
 *              (3) /my-account/ no muestra login ni dashboard de WooCommerce
 *                  (sin sesión -> login de SWPM; con sesión -> ficha de SWPM);
 *              (4) el checkout no muestra el login de WooCommerce: ofrece un enlace
 *                  al login de SWPM que vuelve al checkout.
 *
 * Desactivar las partes 2-4 sin tocar la 1, en wp-config.php:
 *   define( 'RW_SWPM_UNIFIED_LOGIN', false );
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ¿Hay sesión de socio? SWPM puede tener sesión sin usuario WordPress emparejado
 * (miembros sin wp_users), por eso no basta is_user_logged_in().
 */
function rw_swpm_is_logged_in() {
    if ( is_user_logged_in() ) {
        return true;
    }
    return class_exists( 'SwpmMemberUtils' ) && SwpmMemberUtils::is_member_logged_in();
}

/** URL de la página con el login (logueado: ficha del socio) de SWPM. */
function rw_swpm_login_page_url() {
    return home_url( '/professional-area/' );
}

/**
 * URL de la ficha del socio (Edit Profile) de SWPM. Se lee del ajuste de SWPM
 * "Profile Page URL" y, si no estuviera definido, cae en /edit-profile/.
 */
function rw_swpm_profile_url() {
    $url = '';
    if ( class_exists( 'SwpmSettings' ) ) {
        $url = (string) SwpmSettings::get_instance()->get_value( 'profile-page-url' );
    }
    return $url ? $url : home_url( '/edit-profile/' );
}

/** URL de logout de SWPM (cierra también la sesión de WP). */
function rw_swpm_logout_url() {
    return add_query_arg( 'swpm-logout', 'true', home_url( '/' ) );
}

/** Login de SWPM que, al terminar, vuelve a $return_url. */
function rw_swpm_login_url_returning_to( $return_url ) {
    return add_query_arg( 'swpm_redirect_to', rawurlencode( $return_url ), rw_swpm_login_page_url() );
}

/**
 * Destino solicitado vía swpm_redirect_to, validado (solo hosts permitidos).
 * El form de login de SWPM hace POST a la URL actual (action=""), por lo que el
 * parámetro llega en la query string aunque la petición sea POST.
 */
function rw_swpm_requested_redirect() {
    if ( empty( $_REQUEST['swpm_redirect_to'] ) ) {
        return '';
    }
    $url = esc_url_raw( wp_unslash( $_REQUEST['swpm_redirect_to'] ) );
    if ( empty( $url ) ) {
        return '';
    }
    // Si el host no está permitido devuelve '' (fallback) en lugar de redirigir fuera.
    return wp_validate_redirect( $url, '' );
}

/* ------------------------------------------------------------------------- *
 * 1) Login de SWPM: respetar swpm_redirect_to.
 *    Por defecto SWPM solo lee redirect_to y, si no existe, recarga la página
 *    actual: quien llegaba desde un PDF protegido acababa en /professional-area/.
 * ------------------------------------------------------------------------- */
add_filter( 'swpm_after_login_redirect_url', function ( $url ) {
    $target = rw_swpm_requested_redirect();
    return $target ? $target : $url;
} );

/* ------------------------------------------------------------------------- *
 * 1b) reCAPTCHA: evitar que CF7 (v3) y el add-on de SWPM (v2) carguen api.js a la vez.
 *     Contact Form 7 encola su reCAPTCHA v3 en TODAS las páginas aunque no haya
 *     formulario (wpcf7_recaptcha_enqueue_scripts, wp_enqueue_scripts prio 20). En las
 *     páginas con formularios de SWPM (login, registro, reseteo, perfil) eso carga
 *     api.js dos veces con claves distintas y Google devuelve
 *     "Invalid site key or not loaded in api.js". Aquí se retira el de CF7 en esas
 *     páginas, salvo que contengan un formulario de CF7.
 *     (Siempre activo; no depende de RW_SWPM_UNIFIED_LOGIN.)
 * ------------------------------------------------------------------------- */
add_action( 'wp_enqueue_scripts', function () {
    if ( ! is_singular() ) {
        return;
    }
    $post = get_post();
    if ( ! $post ) {
        return;
    }
    $content = (string) $post->post_content;

    // Si la página tiene un formulario de CF7, no tocar nada.
    if ( has_shortcode( $content, 'contact-form-7' ) ) {
        return;
    }

    $swpm_shortcodes = array( 'swpm_login_form', 'swpm_registration_form', 'swpm_reset_form', 'swpm_profile_form', 'swpm_mini_login' );
    $is_swpm_page    = is_page( array( 'professional-area', 'professional-area-registration', 'change-password' ) );
    foreach ( $swpm_shortcodes as $sc ) {
        if ( has_shortcode( $content, $sc ) ) {
            $is_swpm_page = true;
            break;
        }
    }
    if ( ! $is_swpm_page ) {
        return;
    }

    // Prioridad 100: después de que CF7 los registre/encole (prio 20).
    wp_dequeue_script( 'wpcf7-recaptcha' );   // Su inline "var wpcf7_recaptcha" va con este handle.
    wp_dequeue_script( 'google-recaptcha' );  // api.js?render=<clave v3>
}, 100 );

if ( defined( 'RW_SWPM_UNIFIED_LOGIN' ) && ! RW_SWPM_UNIFIED_LOGIN ) {
    return;
}

/* ------------------------------------------------------------------------- *
 * 2) Cabecera: todo apunta a SWPM.
 * ------------------------------------------------------------------------- */
add_filter( 'basel_get_header_links', function ( $links ) {
    if ( ! is_array( $links ) ) {
        return $links;
    }
    // Socio con sesión SWPM pero sin usuario WP: Basel pinta "Login / Register"; lo cambiamos por Mi cuenta + Logout.
    if ( rw_swpm_is_logged_in() && ! is_user_logged_in() ) {
        $out = array();
        foreach ( $links as $link ) {
            $c = isset( $link['class'] ) ? $link['class'] : '';
            $is_login = false !== strpos( $c, 'login-side-opener' )
                || ( '' === $c && isset( $link['url'] ) && function_exists( 'wc_get_page_permalink' ) && trailingslashit( $link['url'] ) === trailingslashit( wc_get_page_permalink( 'myaccount' ) ) );
            if ( $is_login ) {
                $out[] = array( 'label' => esc_html__( 'My Account', 'basel' ), 'url' => rw_swpm_profile_url(), 'class' => 'my-account' );
                $out[] = array( 'label' => esc_html__( 'Logout', 'basel' ), 'url' => rw_swpm_logout_url(), 'class' => 'logout' );
            } else {
                $out[] = $link;
            }
        }
        $links = $out;
    }
    foreach ( $links as &$link ) {
        $class = isset( $link['class'] ) ? $link['class'] : '';

        if ( false !== strpos( $class, 'login-side-opener' ) ) {
            // "Login / Register": al login de SWPM, sin abrir el panel lateral de WooCommerce.
            $link['url']   = rw_swpm_login_page_url();
            $link['class'] = trim( str_replace( 'login-side-opener', '', $class ) );
        } elseif ( 'my-account' === $class ) {
            $link['url'] = rw_swpm_profile_url(); // Ficha de socio de SWPM (con menú lateral, ver sección 5).
        } elseif ( 'logout' === $class ) {
            $link['url'] = rw_swpm_logout_url();
        }
    }
    unset( $link );
    return $links;
} );

// Quitar el panel "Sign in" (login de WooCommerce) que el tema imprime en todas las páginas.
add_action( 'wp', function () {
    if ( function_exists( 'basel_sidebar_login_form' ) ) {
        remove_action( 'basel_after_body_open', 'basel_sidebar_login_form', 10 );
    }
} );

/* ------------------------------------------------------------------------- *
 * 3) /my-account/: sin login ni dashboard de WooCommerce.
 *    - Sin sesión  -> login de SWPM (volviendo a la URL pedida).
 *    - Con sesión, página base -> ficha de socio de SWPM.
 *    Los endpoints con sesión (pedidos, descargas...) siguen funcionando.
 *    "lost-password" queda accesible (enlaces de reseteo de WP ya enviados).
 * ------------------------------------------------------------------------- */
add_action( 'template_redirect', function () {
    if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
        return;
    }
    if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
        return; // No interferir con envíos de formularios.
    }
    if ( rw_swpm_is_logged_in() ) {
        // Con sesión: la página base va a la ficha de SWPM; los endpoints (pedidos...) siguen.
        if ( ! is_wc_endpoint_url() ) {
            wp_safe_redirect( rw_swpm_profile_url() );
            exit;
        }
        return;
    }
    if ( is_wc_endpoint_url( 'lost-password' ) ) {
        return;
    }
    // Endpoint concreto (pedido, descarga...): volver ahí tras el login. Página base: login a secas.
    $return = is_wc_endpoint_url() ? home_url( '/' . trim( $GLOBALS['wp']->request, '/' ) . '/' ) : '';
    wp_safe_redirect( $return ? rw_swpm_login_url_returning_to( $return ) : rw_swpm_login_page_url() );
    exit;
} );

/* ------------------------------------------------------------------------- *
 * 4) Checkout: sin login de WooCommerce; enlace al login de SWPM que vuelve aquí.
 * ------------------------------------------------------------------------- */
add_action( 'wp', function () {
    remove_action( 'woocommerce_before_checkout_form', 'woocommerce_checkout_login_form', 10 );
} );

add_action( 'woocommerce_before_checkout_form', function () {
    if ( rw_swpm_is_logged_in() || ! function_exists( 'wc_get_checkout_url' ) ) {
        return;
    }
    printf(
        '<div class="woocommerce-info"><span class="login-message">%s</span> <a href="%s">%s</a></div>',
        esc_html__( 'Do you already have an account in our Professional Area?', 'woocommerce' ),
        esc_url( rw_swpm_login_url_returning_to( wc_get_checkout_url() ) ),
        esc_html__( 'Click here to log in', 'woocommerce' )
    );
}, 10 );

/* ------------------------------------------------------------------------- *
 * 5) Ficha de socio de SWPM con el aspecto de la cuenta de WooCommerce:
 *    menú lateral (My profile / Logout) + contenido central.
 *    No modifica la página en la BD: envuelve su contenido al renderizarlo.
 * ------------------------------------------------------------------------- */

/** ¿Es la petición actual la ficha de socio de SWPM? */
function rw_swpm_is_profile_page() {
    if ( ! is_singular( 'page' ) ) {
        return false;
    }
    $current = trailingslashit( (string) get_permalink() );
    return $current === trailingslashit( rw_swpm_profile_url() );
}

add_filter( 'the_content', function ( $content ) {
    static $done = false;
    if ( $done || ! rw_swpm_is_logged_in() || ! in_the_loop() || ! is_main_query() || ! rw_swpm_is_profile_page() ) {
        return $content;
    }
    $done = true; // Solo una vez por petición (evita envolver extractos/widgets).

    // El formulario reutiliza el del registro; con sesión iniciada es la ficha del socio.
    $content = str_replace(
        '<h3>REGISTRATION TO OUR PROFESSIONAL AREA</h3>',
        '<h3>' . esc_html__( 'MY PROFILE', 'woocommerce' ) . '</h3>',
        $content
    );

    // Botón de envío: en la ficha de un socio ya registrado es "Update", no "Register".
    $content = preg_replace(
        '/(<input\b[^>]*\bname="swpm-fb-submit"[^>]*\bvalue=")Register(")/i',
        '$1' . esc_attr__( 'Update', 'woocommerce' ) . '$2',
        $content
    );

    $items = array(
        'profile' => array( __( 'My profile', 'woocommerce' ), rw_swpm_profile_url(), true ),
    );
    $items['logout'] = array( __( 'Logout', 'woocommerce' ), rw_swpm_logout_url(), false );

    $nav = '';
    foreach ( $items as $key => $item ) {
        $nav .= sprintf(
            '<li class="rw-account-nav-link rw-account-nav-link--%1$s%2$s"><a href="%3$s"%4$s>%5$s</a></li>',
            esc_attr( $key ),
            $item[2] ? ' is-active' : '',
            esc_url( $item[1] ),
            $item[2] ? ' aria-current="page"' : '',
            esc_html( $item[0] )
        );
    }

    return '<div class="rw-account">'
        . '<div class="rw-account-sidebar">'
        .   '<h3 class="rw-account-title">' . esc_html__( 'My account', 'woocommerce' ) . '</h3>'
        .   '<nav class="rw-account-nav" aria-label="' . esc_attr__( 'Account pages', 'woocommerce' ) . '"><ul>' . $nav . '</ul></nav>'
        . '</div>'
        . '<div class="rw-account-content">' . $content . '</div>'
        . '</div>';
}, 20 );

// Estilos con los colores corporativos (azul #006ab4 / #0060a8 / #daecfd, naranja #f39910), solo en la ficha.
add_action( 'wp_head', function () {
    if ( ! rw_swpm_is_logged_in() || ! rw_swpm_is_profile_page() ) {
        return;
    }
    ?>
    <style id="rw-account-css">
    .rw-account{margin-left:-15px;margin-right:-15px}
    .rw-account::after{content:"";display:table;clear:both}
    .rw-account-sidebar,.rw-account-content{float:left;padding-left:15px;padding-right:15px;box-sizing:border-box}
    .rw-account-sidebar{width:30%}
    .rw-account-content{width:70%}
    .rw-account-title{margin:0;padding:15px 20px;text-align:center;font-size:16px;font-weight:bold;text-transform:uppercase;background:#006ab4;color:#fff;border-bottom:none}
    .rw-account-nav{margin-bottom:40px}
    .rw-account-nav ul{margin:0;padding:0;list-style:none;border:1px solid #daecfd;border-top:none}
    .rw-account-nav li{border-bottom:1px solid #daecfd}
    .rw-account-nav li:last-child{border-bottom:none}
    .rw-account-nav li a{display:block;padding:14px 20px;font-size:12px;text-transform:uppercase;text-decoration:none;color:#474747;border-left:3px solid transparent}
    .rw-account-nav li a:hover{background:#daecfd;color:#006ab4}
    .rw-account-nav li.is-active>a{background:#daecfd;color:#0060a8;font-weight:bold;border-left-color:#006ab4;cursor:default}
    .rw-account-nav li.rw-account-nav-link--logout a:hover{background:#fdf1dc;color:#f39910}
    @media (max-width:767px){
        .rw-account-sidebar,.rw-account-content{float:none;width:100%}
    }
    </style>
    <?php
} );

// Menú de las páginas de pedidos de WooCommerce: "Dashboard" pasa a ser la ficha de SWPM.
add_filter( 'woocommerce_account_menu_items', function ( $items ) {
    if ( isset( $items['dashboard'] ) ) {
        $items['dashboard'] = __( 'My profile', 'woocommerce' ); // /my-account/ redirige a la ficha (sección 3).
    }
    return $items;
} );

/* ------------------------------------------------------------------------- *
 * 6) Cabecera: icono de logout justo después de la cesta (solo con sesión).
 *    El tema Basel no ofrece ningún hook tras la cesta, así que se redefine
 *    basel_header_block_cart() (función "pluggable": el tema la declara solo si
 *    no existe). Es una copia de la versión de Basel 5.9.3 + el icono. Si se
 *    actualiza Basel y cambia esa función, revisar o retirar esta sección.
 *    Desactivar con: define( 'RW_HEADER_LOGOUT_ICON', false );
 * ------------------------------------------------------------------------- */
if ( ( ! defined( 'RW_HEADER_LOGOUT_ICON' ) || RW_HEADER_LOGOUT_ICON ) && ! function_exists( 'basel_header_block_cart' ) ) {

    function basel_header_block_cart() {
        $position    = basel_get_opt( 'cart_position' );
        $design      = basel_get_opt( 'shopping_cart' );
        $extra_class = 'basel-cart-icon';

        if ( basel_get_opt( 'shopping_icon_alt' ) ) {
            $extra_class .= ' basel-cart-alt';
        }

        if ( 'side' === $position && 'without' !== $position ) {
            $extra_class .= ' cart-widget-opener';
        }

        if ( ! basel_woocommerce_installed() || 'disable' === $design || ( ! is_user_logged_in() && basel_get_opt( 'login_prices' ) ) ) {
            return;
        }
        ?>
        <div class="shopping-cart basel-cart-design-<?php echo esc_attr( $design ); ?> <?php echo esc_attr( $extra_class ); ?>">
            <a href="<?php echo esc_url( wc_get_cart_url() ); ?>">
                <span><?php esc_html_e( 'Cart', 'basel' ); ?> (<span>o</span>)</span>
                <span class="basel-cart-totals">
                    <?php basel_cart_count(); ?>
                    <span class="subtotal-divider">/</span>
                    <?php basel_cart_subtotal(); ?>
                </span>
            </a>
            <?php if ( 'side' !== $position && 'without' !== $position ) : ?>
                <div class="dropdown-wrap-cat">
                    <div class="dropdown-cat">
                        <?php the_widget( 'WC_Widget_Cart', 'title=' ); ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
        // --- Añadido: icono de logout tras la cesta ---
        if ( rw_swpm_is_logged_in() ) {
            printf(
                '<div class="rw-header-logout"><a href="%1$s" title="%2$s" aria-label="%2$s"><i class="icon-logout" aria-hidden="true"></i></a></div>',
                esc_url( rw_swpm_logout_url() ),
                esc_attr__( 'Logout', 'woocommerce' )
            );
        }
    }

    // El contenedor .right-column>div ya hereda margen y escala del CSS del hijo; aquí cesta e icono.
    add_action( 'wp_head', function () {
        ?>
        <style id="rw-header-cart-css">
        .right-column .shopping-cart{margin-top:20px}
        </style>
        <?php
        if ( ! rw_swpm_is_logged_in() ) {
            return;
        }
        ?>
        <style id="rw-header-logout-css">
        .rw-header-logout a{display:inline-block;width:30px;height:30px;line-height:30px;text-align:center;font-size:30px;text-decoration:none;transition:color .2s}
        .rw-header-logout .icon-logout{font-family:simple-line-icons;font-style:normal;line-height:30px}
        .rw-header-logout .icon-logout:before{color:#006ab4;font-family:Simple-Line-Icons}
        .rw-header-logout a:hover .icon-logout:before{color:#f39910}
        @media (max-width:991px){.rw-header-logout .icon-logout:before{color:#fff}.rw-header-logout a:hover .icon-logout:before{color:#f39910}}
        </style>
        <?php
    } );
}
