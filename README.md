# micro-immunotherapy

Mu-plugins del sitio WordPress [micro-immunotherapy.com](https://www.micro-immunotherapy.com), la web internacional de INT2020.

Este repositorio no contiene la instalación completa de WordPress (core, tema, uploads, etc.), solo los `mu-plugins` (must-use plugins) propios del proyecto, que es lo único de la instalación que requiere control de versiones y despliegue manual.

## Estructura

```
wp-content/mu-plugins/
├── 0-worker.php          # Loader de ManageWP Worker (generado automáticamente)
├── rw-swpm-onboarding.php # Paso obligatorio tras el registro: formulario CF7 16805 -> campos SWPM
├── rw-swpm-sync.php      # Sincroniza los socios de SWPM con los usuarios/meta de WooCommerce
└── swpm-protected-docs.php  # Protege documentos (PDF) bajo wp-content/uploads exigiendo sesión de socio SWPM
```

## swpm-protected-docs.php

Restringe la descarga de una lista de documentos (definida en `labolife_swpm_protected_documents()`) alojados en `wp-content/uploads/` sin necesidad de moverlos fuera de la carpeta de subidas habitual.

Si un visitante sin sesión de socio (Simple WordPress Membership) intenta acceder a uno de esos documentos:

1. Se le redirige a la página de login (`/professional-area/`) con el documento original codificado en el parámetro `swpm_redirect_to`.
2. Si ya tiene cuenta y se loguea, el addon "After Login Redirection" de SWPM lee ese parámetro y le lleva directo al documento.
3. Si no tiene cuenta, el botón "Register" de esa página (enlace estático) se reescribe por JS para propagar `swpm_redirect_to`; al completar el registro, un filtro sobre `swpm_after_registration_redirect_url` le lleva igualmente al documento en vez de a la URL fija configurada en los ajustes de SWPM.

## rw-swpm-sync.php

Puente entre Simple Membership (SWPM) y WooCommerce: cuando se crea o actualiza un socio en SWPM, crea (si hace falta) el usuario de WordPress correspondiente y sincroniza sus datos de facturación (`billing_*`) en los user meta de WooCommerce.

## rw-swpm-onboarding.php

Paso obligatorio en el primer ingreso tras registrarse: el socio ve el formulario de Contact Form 7 con ID 16805 en `/complete-your-profile/` y, hasta que lo envíe, cualquier otra página del sitio (y los documentos protegidos) le redirige allí; solo puede cerrar sesión.

- Solo afecta a socios que se registran por el formulario del front tras desplegar el fichero (meta `rw_onboarding_pending` en `swpm_members_meta_tbl`). Al enviar se sustituye por `rw_onboarding_completed`.
  - El formulario de alta real del sitio usa el addon "SWPM Form Builder", que dispara `swpm_front_end_registration_complete_fb` (con `member_id` ya en los datos del hook) en vez del hook nativo de SWPM `swpm_front_end_registration_complete_user_data`. El marcado como pendiente escucha ambos hooks, por si en algún momento se usa el registro nativo.
- Al enviarlo, redirige a `/member-professional-area/` (configurable con `RW_ONBOARDING_NEXT_URL`), salvo que el socio llegara al paso desde un recurso protegido concreto (p. ej. un PDF), en cuyo caso vuelve ahí.
- Los valores se guardan en `swpm_form_builder_custom`, asociados al `form_id 1` ("Professional Registration", nivel 2: el formulario de registro real de `/professional-area-registration/`, confirmado en `wpgr_swpm_form_builder_forms`).
- El enlace campo CF7 → campo SWPM está verificado a mano contra la base de datos de producción (`rw_onb_known_field_map()` en el propio fichero):

  | Campo CF7 | Campo SWPM (`field_id`) |
  |---|---|
  | `job_title_en` | 123 — Courtesy Title |
  | `address` | 377 — Street Address |
  | `city` | 379 — City |
  | `zip` | 381 — Postal Code |
  | `especialidad_principal` | 43 — Main speciality |
  | `otros_profesionales` | 373 — Other specialities |
  | `phone` | columna `phone` de `swpm_members_tbl` (no es un campo `custom`: el `field_id` 59 es `primary_phone`) |
  | `email` | columna `email` de `swpm_members_tbl`. Campo oculto `[hidden email default:user_email]`: función nativa de CF7 (sin código propio) que lo rellena con el email del usuario de WordPress con sesión iniciada; el visitante no lo ve ni lo edita. Solo funciona si el socio tiene usuario de WP emparejado y con sesión de WP, no solo sesión SWPM |

  Los demás campos del CF7 16805 (`profession`, `use_of_microimmunotherapy`, `areas_of_interest`, la pregunta de servicios, `origin`) no tenían un equivalente real en SWPM (mismo label pero opciones distintas, p. ej. "How did you know us?" con 6 opciones en SWPM frente a 24 en CF7) y se crean automáticamente la primera vez, con el mismo label y nombre que en CF7 (ya creados en producción: `field_id` 425-429). El enlace se cachea en la opción `rw_onboarding_field_map` y se puede forzar con el filtro del mismo nombre.
- Constantes opcionales: `RW_ONBOARDING`, `RW_ONBOARDING_CF7_ID`, `RW_ONBOARDING_SLUG`.
- **Estilo**: el formulario (contenido del CF7 16805 en sí, editado directamente en producción) se reestructuró con contenedores `rw-cf7-row-2/3/full` para seguir el mismo grid de 2/3 columnas (colapsa a 1 en `≤767px`) que ya usa el registro de SWPM (`basel-child/style.css`, `.swpm-fieldset-N .swpm-section-N`); el CSS equivalente se imprime solo en `/complete-your-profile/` (`rw_onb_print_css()`).
- **Corrección de un fallo pre-existente del CF7 16805**: `areas_of_interest` y la pregunta de servicios usaban `[radio* ...]`; `radio*` no es un tipo válido en Contact Form 7, así que esos dos campos nunca se procesaban como control de formulario. Se corrigió a `[radio ...]`. No hace falta nada más para que sean obligatorios: CF7 exige una opción marcada en todo campo `radio`, con o sin asterisco (que de hecho no existe para ese tipo); el asterisco solo aplica — y es necesario — para `checkbox*` (`profession`, `use_of_microimmunotherapy`, ya correctos).

## Despliegue

Los ficheros de `wp-content/mu-plugins/` se despliegan copiándolos tal cual a la carpeta `wp-content/mu-plugins/` del servidor. WordPress carga automáticamente cualquier `.php` en el nivel raíz de esa carpeta, sin necesidad de activación.

## Ramas

- `main`: versión estable, desplegada en producción.
- `develop`: rama de desarrollo.

Ver [CHANGELOG.md](./CHANGELOG.md) para el historial de cambios.
