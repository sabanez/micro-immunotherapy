<?php
/**
 * Plugin Name: SWPM - Formulario obligatorio tras el registro (onboarding)
 * Description: Tras registrarse, el socio de SWPM debe rellenar el formulario de Contact Form 7
 *              con ID 16805 en su primer ingreso al área privada. Hasta que lo envíe no puede
 *              navegar por el sitio ni abrir documentos protegidos (solo ver el formulario o
 *              cerrar sesión).
 *
 *              Los valores enviados se guardan en los campos personalizados del Form Builder de
 *              SWPM (tabla swpm_form_builder_custom, form_id 1 "Professional Registration" -
 *              nivel 2, el formulario de registro real de /professional-area-registration/),
 *              asociados al socio con sesión iniciada. El enlace campo CF7 <-> campo SWPM está
 *              verificado a mano contra la base de datos de producción (ver RW_ONB_KNOWN_FIELDS);
 *              los campos de CF7 sin equivalente se crean con el mismo label y nombre que en CF7.
 *              "phone" y "email" no usan la tabla de campos personalizados: se guardan como
 *              columnas directas de swpm_members_tbl. "email" es un campo oculto del propio
 *              CF7 ([hidden email default:user_email], función nativa de Contact Form 7: usa
 *              el email del usuario de WordPress con sesión iniciada); no hace falta código
 *              aquí para rellenarlo. Nota: solo funciona si el socio tiene usuario de WP
 *              emparejado y con sesión de WP (no solo sesión SWPM); ver rw-swpm-login-flow.php,
 *              que ya advierte de socios sin usuario de WP emparejado.
 *
 *              De paso se corrigió un fallo real del CF7 16805: los campos "areas_of_interest"
 *              y "par_quels_services_de_l_institut..." usaban "[radio* ...]", un tipo que CF7 no
 *              registra (no existe variante obligatoria de "radio" con asterisco); por eso nunca
 *              funcionaban como control de formulario. Se corrigió la sintaxis a "[radio ...]".
 *              No hace falta nada más para que sean obligatorios: CF7 (modules/checkbox.php,
 *              wpcf7_swv_add_checkbox_rules) exige una opción marcada en TODO campo "radio" sin
 *              necesidad de asterisco; el asterisco solo existe (y es necesario) para "checkbox*",
 *              que ya se usa correctamente en "profession" y "use_of_microimmunotherapy".
 *
 * Estilo: el formulario se reestructuró (mismos nombres/opciones de campo, solo contenedores y
 * labels) para poder aplicar el mismo grid responsive de 2/3 columnas que ya usa el registro de
 * SWPM en basel-child/style.css (swpm-fieldset-N / swpm-section-N), con clases rw-cf7-row-2/3/full;
 * el CSS equivalente para CF7 se imprime solo en esta página (rw_onb_print_css()).
 *
 * Quién lo debe rellenar: solo los socios que se registran con el formulario de registro del
 * front DESPUÉS de instalar este fichero (se marcan con el meta rw_onboarding_pending). Los socios
 * anteriores no se ven afectados.
 *
 * Al enviar el formulario (o al volver a pisar el paso ya completado), si no venía de un
 * recurso protegido concreto (rw_next), el destino es /member-professional-area/.
 *
 * Ajustes opcionales (wp-config.php):
 *   define( 'RW_ONBOARDING', false );            // Desactiva todo.
 *   define( 'RW_ONBOARDING_CF7_ID', 16805 );     // ID del formulario CF7.
 *   define( 'RW_ONBOARDING_SLUG', 'complete-your-profile' ); // Ruta de la página del paso.
 *   define( 'RW_ONBOARDING_NEXT_URL', '...' );   // Destino tras completarlo (por defecto /member-professional-area/).
 *
 * Filtros: rw_onboarding_field_map (array nombre_cf7 => field_id de SWPM, para forzar un enlace).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( defined( 'RW_ONBOARDING' ) && ! RW_ONBOARDING ) {
    return;
}

const RW_ONB_META_PENDING   = 'rw_onboarding_pending';
const RW_ONB_META_COMPLETED = 'rw_onboarding_completed';
const RW_ONB_OPTION_MAP     = 'rw_onboarding_field_map';

function rw_onb_form_id() {
    return defined( 'RW_ONBOARDING_CF7_ID' ) ? (int) RW_ONBOARDING_CF7_ID : 16805;
}

/* ------------------------------------------------------------------------- *
 * Eximir este formulario de la verificación de reCAPTCHA v3 de CF7.
 * Solo lo ve un socio ya autenticado (no es un formulario público abierto a
 * bots), así que no necesita reCAPTCHA. Prioridad 999 para correr DESPUÉS del
 * filtro nativo del módulo (prioridad 9, modules/recaptcha/recaptcha.php) y
 * revertir su veredicto si marcó spam por un token vacío/inválido.
 * ------------------------------------------------------------------------- */
/* ------------------------------------------------------------------------- *
 * "Main speciality" (especialidad_principal) solo es obligatorio si Occupation
 * (main-profession) = Doctor. "Other specialities" (otros_profesionales) es
 * obligatorio si Occupation = Therapist, o si Occupation = Doctor y
 * especialidad_principal = "Other". Con Occupation = Pharmacist (y sin elegir
 * "Other" en especialidad_principal), ninguno de los dos se exige. Ambos
 * campos son [select] (no [select*]) en el formulario; aquí se valida como
 * obligatorio solo cuando corresponde. El mostrar/ocultar en el navegador va
 * por JS en rw_onb_render_page(); esto es la validación real de servidor.
 * ------------------------------------------------------------------------- */
add_filter( 'wpcf7_validate_select', function ( $result, $tag ) {
    if ( ! in_array( $tag->name, array( 'especialidad_principal', 'otros_profesionales' ), true ) ) {
        return $result;
    }
    $submission = WPCF7_Submission::get_instance();
    if ( ! $submission || $submission->get_contact_form()->id() !== rw_onb_form_id() ) {
        return $result;
    }
    $profession   = (string) $submission->get_posted_data( 'main-profession' );
    $especialidad = (string) $submission->get_posted_data( 'especialidad_principal' );
    $value        = trim( (string) $submission->get_posted_data( $tag->name ) );

    if ( 'especialidad_principal' === $tag->name ) {
        $required = ( 'Doctor' === $profession );
    } else { // otros_profesionales
        $required = ( 'Therapist' === $profession )
            || ( 'Doctor' === $profession && 'Other' === $especialidad );
    }

    if ( $required && '' === $value ) {
        $result->invalidate( $tag, wpcf7_get_message( 'invalid_required' ) );
    }
    return $result;
}, 10, 2 );

add_filter( 'wpcf7_spam', function ( $spam, $submission ) {
    $contact_form = $submission ? $submission->get_contact_form() : null;
    if ( $contact_form && (int) $contact_form->id() === rw_onb_form_id() ) {
        return false;
    }
    return $spam;
}, 999, 2 );

function rw_onb_slug() {
    return defined( 'RW_ONBOARDING_SLUG' ) ? trim( RW_ONBOARDING_SLUG, '/' ) : 'complete-your-profile';
}

function rw_onb_url( $next = '' ) {
    $url = home_url( '/' . rw_onb_slug() . '/' );
    return $next ? add_query_arg( 'rw_next', rawurlencode( $next ), $url ) : $url;
}

/** ID del socio SWPM con sesión iniciada (0 si no hay). */
function rw_onb_current_member_id() {
    if ( ! class_exists( 'SwpmAuth' ) ) {
        return 0;
    }
    $auth = SwpmAuth::get_instance();
    return $auth->is_logged_in() ? (int) $auth->get( 'member_id' ) : 0;
}

function rw_onb_member_is_pending( $member_id ) {
    return $member_id && class_exists( 'SwpmMembersMeta' )
        && (bool) SwpmMembersMeta::get( $member_id, RW_ONB_META_PENDING, true );
}

/** ¿El socio con sesión debe rellenar el formulario? (los administradores de WP nunca) */
function rw_onb_current_member_must_complete() {
    if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
        return false;
    }
    return rw_onb_member_is_pending( rw_onb_current_member_id() );
}

/* ------------------------------------------------------------------------- *
 * 1) Marcar como pendiente a quien se registra desde el front.
 * ------------------------------------------------------------------------- */
add_action( 'swpm_front_end_registration_complete_user_data', function ( $member_info ) {
    if ( empty( $member_info['user_name'] ) || ! class_exists( 'SwpmMemberUtils' ) || ! class_exists( 'SwpmMembersMeta' ) ) {
        return;
    }
    $member = SwpmMemberUtils::get_user_by_user_name( $member_info['user_name'] );
    if ( $member && ! empty( $member->member_id ) ) {
        SwpmMembersMeta::delete( $member->member_id, RW_ONB_META_PENDING );
        SwpmMembersMeta::add( $member->member_id, RW_ONB_META_PENDING, 1 );
    }
} );

/* ------------------------------------------------------------------------- *
 * 1b) Este sitio usa el addon "SWPM Form Builder" para el formulario de alta,
 * que NO dispara 'swpm_front_end_registration_complete_user_data' (el hook nativo
 * de SWPM al que se enganchaba el bloque anterior), sino 'swpm_front_end_registration_complete_fb',
 * con $data['member_id'] ya disponible directamente (sin necesidad de buscar por user_name).
 * ------------------------------------------------------------------------- */
add_action( 'swpm_front_end_registration_complete_fb', function ( $data ) {
    if ( empty( $data['member_id'] ) || ! class_exists( 'SwpmMembersMeta' ) ) {
        return;
    }
    $member_id = (int) $data['member_id'];
    SwpmMembersMeta::delete( $member_id, RW_ONB_META_PENDING );
    SwpmMembersMeta::add( $member_id, RW_ONB_META_PENDING, 1 );
} );

/* ------------------------------------------------------------------------- *
 * 2) Bloqueo: mientras esté pendiente, todo (GET) lleva al formulario.
 * ------------------------------------------------------------------------- */
add_action( 'template_redirect', function () {
    if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }
    if ( isset( $_GET['swpm-logout'] ) ) {
        return; // Siempre se puede cerrar sesión.
    }

    $method  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
    $is_get  = in_array( $method, array( 'GET', 'HEAD' ), true );
    $on_step = trim( (string) $GLOBALS['wp']->request, '/' ) === rw_onb_slug();

    if ( $on_step ) {
        // Vista previa para administradores: ver el paso sin ser socio ni estar pendiente.
        // No guarda nada ni afecta a ningún socio real. https://.../complete-your-profile/?rw_onb_preview=1
        if ( $is_get && isset( $_GET['rw_onb_preview'] ) && current_user_can( 'manage_options' ) ) {
            rw_onb_render_page();
            exit;
        }
        $member = rw_onb_current_member_id();
        if ( ! $member ) {
            if ( $is_get ) {
                wp_safe_redirect( home_url( '/professional-area/' ) );
                exit;
            }
            return; // POST sin socio: no debería ocurrir; no interferir.
        }
        // Si ya no queda pendiente, redirigir al destino final. Esto cubre tanto una
        // visita GET normal una vez completado como el propio POST de envío del CF7: su
        // envío apunta a esta misma URL, pero es una navegación completa del navegador
        // (no AJAX; confirmado: la respuesta es una página HTML entera, no un fragmento),
        // así que seguir con normalidad el patrón POST/redirect/GET es correcto aquí.
        if ( ! rw_onb_current_member_must_complete() ) {
            wp_safe_redirect( rw_onb_next_url() );
            exit;
        }
        rw_onb_render_page();
        exit;
    }

    if ( rw_onb_current_member_must_complete() ) {
        $here = home_url( add_query_arg( array() ) );
        wp_safe_redirect( rw_onb_url( $here ) );
        exit;
    }
}, 0 );

// Documentos protegidos (swpm-protected-docs.php se ejecuta en init, antes de template_redirect).
add_action( 'init', function () {
    $path = isset( $_SERVER['REQUEST_URI'] ) ? (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
    if ( false === strpos( $path, '/wp-content/uploads/' ) ) {
        return;
    }
    if ( rw_onb_current_member_must_complete() ) {
        wp_safe_redirect( rw_onb_url( home_url( $path ) ) );
        exit;
    }
}, 0 );

/** Destino por defecto tras completar el paso (sin rw_next, p.ej. al enviar el formulario). */
function rw_onb_default_next_url() {
    return defined( 'RW_ONBOARDING_NEXT_URL' )
        ? RW_ONBOARDING_NEXT_URL
        : 'https://www.micro-immunotherapy.com/member-professional-area/';
}

/** Destino tras completar: el solicitado (rw_next, validado) o el destino por defecto. */
function rw_onb_next_url() {
    if ( ! empty( $_GET['rw_next'] ) ) {
        $url = wp_validate_redirect( esc_url_raw( rawurldecode( wp_unslash( $_GET['rw_next'] ) ) ), '' );
        if ( $url && trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) !== rw_onb_slug() ) {
            return $url;
        }
    }
    return rw_onb_default_next_url();
}

/* ------------------------------------------------------------------------- *
 * 3) Página del paso (ruta virtual, con cabecera y pie del tema).
 * ------------------------------------------------------------------------- */
function rw_onb_render_page() {
    global $wp_query;
    $wp_query->is_404 = false;
    status_header( 200 );
    nocache_headers();

    add_filter( 'pre_get_document_title', function () {
        return 'Complete your profile';
    } );
    add_filter( 'wp_robots', function ( $robots ) {
        $robots['noindex']  = true;
        $robots['nofollow'] = true;
        return $robots;
    } );

    // No llamar a wpcf7_enqueue_scripts()/wpcf7_enqueue_styles() aquí: CF7 ya encola su
    // propio JS/CSS (y su integración de reCAPTCHA) automáticamente en wp_head en TODAS
    // las páginas (comportamiento por defecto, WPCF7_LOAD_JS/WPCF7_LOAD_CSS = true). Llamarlas
    // también a mano duplicaba la inicialización de reCAPTCHA v3 y provocaba el error de
    // Google "Invalid site key or not loaded in api.js" al enviar el formulario.

    add_action( 'wp_head', 'rw_onb_print_css' );

    $next = rw_onb_next_url();

    add_action( 'wp_footer', function () use ( $next ) {
        ?>
        <script>
        document.addEventListener('wpcf7submit', function (e) {
            var s = e.detail && e.detail.status;
            if (s === 'mail_sent' || s === 'mail_failed') {
                setTimeout(function () { window.location.href = <?php echo wp_json_encode( $next ); ?>; }, 1200);
            }
        }, false);

        // "especialidad_principal" solo si Occupation = Doctor. "otros_profesionales"
        // si Occupation = Therapist, o si Occupation = Doctor y especialidad_principal =
        // "Other". Con Occupation = Pharmacist, ninguno de los dos. El required real
        // (condicional) se aplica en servidor (filtro wpcf7_validate_select).
        (function () {
            function fieldEl(form, name) {
                var wrap = form.querySelector('.wpcf7-form-control-wrap[data-name="' + name + '"]');
                return wrap ? wrap.closest('.rw-cond-field') : null;
            }
            function setVisible(el, show) {
                if (!el) { return; }
                // 'block', no '', porque la regla CSS .rw-cond-field{display:none} sigue
                // aplicando si solo se limpia el estilo inline.
                el.style.display = show ? 'block' : 'none';
                if (!show) {
                    var select = el.querySelector('select');
                    if (select) { select.selectedIndex = -1; }
                }
            }
            function sync(form) {
                var profession = '';
                form.querySelectorAll('input[name="main-profession"]').forEach(function (i) {
                    if (i.checked) { profession = i.value; }
                });
                var especialidad = form.querySelector('select[name="especialidad_principal"]');
                var especialidadValue = especialidad ? especialidad.value : '';

                var showEspecialidad = profession === 'Doctor';
                var showOtros = profession === 'Therapist'
                    || ( profession === 'Doctor' && especialidadValue === 'Other' );

                setVisible(fieldEl(form, 'especialidad_principal'), showEspecialidad);
                setVisible(fieldEl(form, 'otros_profesionales'), showOtros);
            }
            document.querySelectorAll('.rw-onboarding form.wpcf7-form').forEach(function (form) {
                sync(form);
                form.addEventListener('change', function (e) {
                    if (e.target && (e.target.name === 'main-profession' || e.target.name === 'especialidad_principal')) {
                        sync(form);
                    }
                });
            });
        })();
        </script>
        <?php
    }, 99 );

    get_header();
    ?>
    <div class="container">
        <div class="row">
            <div class="site-content col-sm-12 rw-onboarding" role="main" style="padding:40px 15px">
                <h2><?php esc_html_e( 'Complete your profile', 'woocommerce' ); ?></h2>
                <p><?php esc_html_e( 'To access the Professional Area, please complete this form. It is a one-time step.', 'woocommerce' ); ?></p>
                <?php echo do_shortcode( '[contact-form-7 id="' . rw_onb_form_id() . '"]' ); ?>
                <p style="margin-top:30px"><a href="<?php echo esc_url( function_exists( 'rw_swpm_logout_url' ) ? rw_swpm_logout_url() : add_query_arg( 'swpm-logout', 'true', home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Logout', 'woocommerce' ); ?></a></p>
            </div>
        </div>
    </div>
    <?php
    get_footer();
}

/**
 * CSS del paso: mismo grid de 2/3 columnas (colapsa a 1 en movil, breakpoint
 * 767px) y mismo acento naranja en selects que ya usa el registro de SWPM
 * (basel-child/style.css, .swpm-fieldset-N .swpm-section-N y
 * .swpm-fieldset-2 select.swpm-select), adaptado a las clases del formulario
 * CF7 16805 (rw-cf7-row-2/3/full, añadidas en su contenido al reestructurarlo).
 * Solo se imprime en esta página (rw_onb_render_page()).
 */
function rw_onb_print_css() {
    ?>
    <style id="rw-onboarding-css">
    .rw-onboarding{max-width:900px;margin:0 auto}
    .rw-onboarding h2{color:#006ab4;text-transform:uppercase;font-weight:bold}
    .rw-onboarding .wpcf7-form label{display:block;margin-bottom:20px;font-weight:bold}
    .rw-onboarding .wpcf7-form input[type=text],
    .rw-onboarding .wpcf7-form input[type=tel],
    .rw-onboarding .wpcf7-form input[type=email],
    .rw-onboarding .wpcf7-form input[type=number],
    .rw-onboarding .wpcf7-form select{
        display:block;width:100%;margin-top:6px;font-weight:normal;
        padding:8px 10px;box-sizing:border-box;border:1px solid #ccc;
    }
    .rw-onboarding .wpcf7-form select{border:1px solid #EF7D00}
    .rw-onboarding .rw-cf7-row{margin-bottom:10px}
    .rw-onboarding .rw-cf7-row-2{display:grid;grid-template-columns:1fr 1fr;gap:20px 5%}
    .rw-onboarding .rw-cf7-row-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:20px 5%}
    .rw-onboarding .rw-cf7-row-2 label,
    .rw-onboarding .rw-cf7-row-3 label{margin-bottom:0}
    .rw-onboarding .rw-cf7-group-label{color:#006ab4}
    .rw-onboarding .rw-cf7-required::after{content:" *";color:#f39910}
    .rw-onboarding .wpcf7-list-item{display:inline-block;margin:0 15px 8px 0}
    .rw-onboarding .wpcf7-list-item input[type=radio],
    .rw-onboarding .wpcf7-list-item input[type=checkbox]{margin-right:6px;margin-top:0;vertical-align:middle}
    .rw-onboarding .rw-cf7-submit{text-align:center;margin-top:20px}
    .rw-onboarding .rw-cf7-submit input[type=submit]{min-width:150px;padding:0.7em 2em;cursor:pointer}
    @media (max-width:767px){
        .rw-onboarding .rw-cf7-row-2,
        .rw-onboarding .rw-cf7-row-3{grid-template-columns:1fr}
    }
    .rw-onboarding .rw-cond-field{display:none}
    </style>
    <?php
}

/* ------------------------------------------------------------------------- *
 * 4) Enlace campos CF7 <-> campos del Form Builder de SWPM.
 * ------------------------------------------------------------------------- */

/**
 * form_id del Form Builder de SWPM que corresponde al registro real (nivel 2),
 * confirmado en wpgr_swpm_form_builder_forms. form_id=10 es el formulario de
 * EDICIÓN de perfil (no el de registro); form_id=12/0 son plantillas de otro add-on.
 */
const RW_ONB_SWPM_FORM_ID = 1;

/**
 * Enlace verificado a mano (2026-12-10) entre los campos del CF7 16805 y los
 * field_id ya existentes en swpm_form_builder_fields (form_id=1, field_key=custom).
 * Los campos de CF7 que no aparezcan aquí se crean automáticamente (ver
 * rw_onb_resolve_field_map()). "phone" no está aquí a propósito: se guarda como
 * columna directa de swpm_members_tbl (ver antes_send_mail más abajo).
 */
function rw_onb_known_field_map() {
    return array(
        'job_title_en'           => 123, // Courtesy Title (select: Dr./Mr./Mrs.)
        'address'                => 377, // Street Address
        'city'                   => 379, // City
        'zip'                    => 381, // Postal Code
        'especialidad_principal' => 43,  // Main speciality (34 opciones)
        'otros_profesionales'    => 373, // Other specialities (19 opciones)
    );
}

/** Campos del formulario CF7: array de name, label, type (básico), values. */
function rw_onb_cf7_fields() {
    if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
        return array();
    }
    $form = WPCF7_ContactForm::get_instance( rw_onb_form_id() );
    if ( ! $form ) {
        return array();
    }

    // Labels: texto del <label> que envuelve al campo, o del <label> suelto
    // justo antes (como "Occupation" o "Which services...", que no envuelven
    // el [tag] sino que van en un <label> aparte delante de él).
    $labels      = array();
    $pending_lbl = '';
    if ( preg_match_all( '/<label[^>]*>(.*?)<\/label>|\[[^\]]+\]/is', (string) $form->prop( 'form' ), $tokens ) ) {
        foreach ( $tokens[0] as $token ) {
            if ( 0 === stripos( $token, '<label' ) ) {
                if ( preg_match_all( '/\[\s*[a-z0-9_]+\*?\s+([A-Za-z0-9_\-]+)/i', $token, $names ) ) {
                    // <label> que envuelve uno o más [tag]: el texto (sin los tags) es su label.
                    $text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( preg_replace( '/\[[^\]]*\]/', ' ', $token ) ) ) );
                    foreach ( $names[1] as $n ) {
                        $labels[ $n ] = $text;
                    }
                    $pending_lbl = '';
                } else {
                    // <label> suelto (sin [tag] dentro): se guarda para el próximo campo.
                    $pending_lbl = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $token ) ) );
                }
            } elseif ( '' !== $pending_lbl ) {
                if ( preg_match( '/^\[\s*[a-z0-9_]+\*?\s+([A-Za-z0-9_\-]+)/i', $token, $m ) ) {
                    $labels[ $m[1] ] = $pending_lbl;
                }
                $pending_lbl = '';
            }
        }
    }

    $skip   = array( 'submit', 'recaptcha', 'quiz', 'captchac', 'captchar', 'file', 'count', 'honeypot' );
    $fields = array();
    foreach ( $form->scan_form_tags() as $tag ) {
        $base = $tag->basetype;
        if ( '' === $tag->name || in_array( $base, $skip, true ) ) {
            continue;
        }
        $label = isset( $labels[ $tag->name ] ) && '' !== $labels[ $tag->name ]
            ? $labels[ $tag->name ]
            : ucfirst( trim( str_replace( array( '-', '_' ), ' ', $tag->name ) ) );
        $fields[ $tag->name ] = array(
            'name'   => $tag->name,
            'label'  => $label,
            'type'   => $base,
            'values' => is_array( $tag->values ) ? array_values( $tag->values ) : array(),
        );
    }
    return $fields;
}

/** Columnas de una tabla (cacheado por petición). */
function rw_onb_table_columns( $table ) {
    global $wpdb;
    static $cache = array();
    if ( ! isset( $cache[ $table ] ) ) {
        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
        $cache[ $table ] = is_array( $cols ) ? $cols : array();
    }
    return $cache[ $table ];
}

/**
 * Devuelve nombre_cf7 => field_id de SWPM, creando los campos que falten.
 * Empieza por el enlace verificado a mano (rw_onb_known_field_map); el resto
 * se busca o se crea una vez y queda guardado en una opción.
 * Los campos que coincidan con una columna estándar de swpm_members_tbl (p.ej.
 * "phone") no entran aquí: se actualizan directamente esa columna (ver más abajo).
 */
function rw_onb_resolve_field_map() {
    global $wpdb;
    $fields_table  = $wpdb->prefix . 'swpm_form_builder_fields';
    $members_table = $wpdb->prefix . 'swpm_members_tbl';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $fields_table ) ) !== $fields_table ) {
        error_log( 'RW onboarding: no existe ' . $fields_table . ' (¿Form Builder de SWPM inactivo?).' );
        return array();
    }
    $cols        = rw_onb_table_columns( $fields_table );
    $std_columns = rw_onb_table_columns( $members_table );

    $cf7 = rw_onb_cf7_fields();
    $map = rw_onb_known_field_map();
    $map = array_merge( $map, (array) get_option( RW_ONB_OPTION_MAP, array() ) );
    $map = array_merge( $map, (array) apply_filters( 'rw_onboarding_field_map', array() ) );

    // Nunca crear un campo de Form Builder para algo que ya es una columna de swpm_members_tbl.
    $cf7_for_custom = array_filter( $cf7, function ( $name ) use ( $std_columns ) {
        return ! in_array( $name, $std_columns, true );
    }, ARRAY_FILTER_USE_KEY );

    $pending = array_diff_key( $cf7_for_custom, $map );
    if ( $pending ) {
        $changed = false;
        foreach ( $pending as $name => $f ) {
            $found = rw_onb_create_swpm_field( $fields_table, $cols, $f );
            if ( $found ) {
                $map[ $name ] = $found;
                $changed      = true;
            }
        }
        if ( $changed ) {
            update_option( RW_ONB_OPTION_MAP, $map, false );
        }
    }
    return array_intersect_key( $map, $cf7_for_custom );
}

/** Crea un campo "custom" en el Form Builder de SWPM (form_id=1) con el mismo label y nombre que en CF7. */
function rw_onb_create_swpm_field( $table, array $cols, array $f ) {
    global $wpdb;

    $type_map = array(
        'text' => 'text', 'email' => 'email', 'tel' => 'phone', 'url' => 'url', 'number' => 'number',
        'range' => 'number', 'textarea' => 'textarea', 'select' => 'select', 'radio' => 'radio',
        'checkbox' => 'checkbox', 'acceptance' => 'checkbox', 'date' => 'date', 'hidden' => 'text',
    );
    $type = isset( $type_map[ $f['type'] ] ) ? $type_map[ $f['type'] ] : 'text';

    $seq = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT MAX(field_sequence) FROM {$table} WHERE form_id = %d", RW_ONB_SWPM_FORM_ID
    ) );

    $data = array(
        'form_id'        => RW_ONB_SWPM_FORM_ID,
        'field_key'      => 'custom',
        'field_type'     => $type,
        'field_name'     => $f['label'],
        'field_options'  => in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ? maybe_serialize( $f['values'] ) : '',
        'field_sequence' => $seq + 1,
        'field_parent'   => 0,
        'field_required' => '',
        'field_size'     => 'medium',
    );
    $data = array_intersect_key( $data, array_flip( $cols ) );

    if ( false === $wpdb->insert( $table, $data ) ) {
        error_log( 'RW onboarding: no se pudo crear el campo SWPM "' . $f['name'] . '": ' . $wpdb->last_error );
        return 0;
    }
    return (int) $wpdb->insert_id;
}

/* ------------------------------------------------------------------------- *
 * 5) Al enviar el formulario: guardar en SWPM y marcar como completado.
 * ------------------------------------------------------------------------- */
add_action( 'wpcf7_before_send_mail', function ( $contact_form, &$abort, $submission ) {
    if ( (int) $contact_form->id() !== rw_onb_form_id() || ! $submission ) {
        return;
    }
    $member_id = rw_onb_current_member_id();
    if ( ! $member_id ) {
        return; // Envío sin sesión de socio: nada que asociar.
    }

    global $wpdb;
    $custom_table  = $wpdb->prefix . 'swpm_form_builder_custom';
    $members_table = $wpdb->prefix . 'swpm_members_tbl';
    $map           = rw_onb_resolve_field_map();
    $cf7           = rw_onb_cf7_fields();

    $std_columns = array_intersect(
        array( 'first_name', 'last_name', 'email', 'phone', 'address_street', 'address_city', 'address_state', 'address_zipcode', 'country', 'company_name', 'gender' ),
        rw_onb_table_columns( $members_table )
    );
    $std_update = array();

    foreach ( $cf7 as $name => $f ) {
        $raw = $submission->get_posted_data( $name );
        if ( null === $raw ) {
            continue;
        }
        $value = is_array( $raw )
            ? ( ( 'checkbox' === $f['type'] || count( $raw ) > 1 ) ? maybe_serialize( array_map( 'sanitize_text_field', $raw ) ) : sanitize_text_field( (string) reset( $raw ) ) )
            : ( 'textarea' === $f['type'] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw ) );

        if ( in_array( $name, $std_columns, true ) ) {
            $std_update[ $name ] = $value;
        }

        if ( empty( $map[ $name ] ) ) {
            continue;
        }
        $field_id = (int) $map[ $name ];
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT value_id FROM {$custom_table} WHERE user_id = %d AND field_id = %d", $member_id, $field_id ) );
        if ( $existing ) {
            $wpdb->update( $custom_table, array( 'value' => $value ), array( 'value_id' => (int) $existing ) );
        } else {
            $wpdb->insert( $custom_table, array( 'user_id' => $member_id, 'field_id' => $field_id, 'value' => $value ) );
        }
    }

    if ( $std_update ) {
        $wpdb->update( $members_table, $std_update, array( 'member_id' => $member_id ) );
    }

    if ( class_exists( 'SwpmMembersMeta' ) ) {
        SwpmMembersMeta::delete( $member_id, RW_ONB_META_PENDING );
        SwpmMembersMeta::delete( $member_id, RW_ONB_META_COMPLETED );
        SwpmMembersMeta::add( $member_id, RW_ONB_META_COMPLETED, time() );
    }

    // Refresca los datos de facturación de WooCommerce con lo recién guardado.
    if ( function_exists( 'rw_swpm_sync_member_to_wc' ) ) {
        rw_swpm_sync_member_to_wc( $member_id );
    }
}, 10, 3 );
