<?php
/**
 * Plugin Name: Fix recursión WooCommerce 11.1+ / YITH Event Tickets
 * Description: WooCommerce >= 11.1 registra ScheduledSalePriceReconciler en el filtro
 *              woocommerce_product_get_price. Este llama a $product->get_price('edit')
 *              esperando que el contexto 'edit' no pase por el filtro, pero
 *              WC_Product_Ticket_Event::get_price() (YITH Event Tickets 1.26.0) ignora
 *              $context y siempre lee en 'view'. Resultado: recursión infinita (fatal
 *              "Maximum call stack size ... reached") en eventos con rebaja programada.
 *
 *              Aquí se envuelve el reconciler para que no actúe sobre esos productos.
 *              Retirar este archivo cuando YITH respete $context en get_price()
 *              (arreglo upstream: `return (float) parent::get_price( $context );`).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'init', function () {
    global $wp_filter;

    $tag      = 'woocommerce_product_get_price';
    $priority = 99;

    if ( empty( $wp_filter[ $tag ] ) || empty( $wp_filter[ $tag ]->callbacks[ $priority ] ) ) {
        return;
    }

    foreach ( $wp_filter[ $tag ]->callbacks[ $priority ] as $callback ) {
        $fn = isset( $callback['function'] ) ? $callback['function'] : null;

        if (
            is_array( $fn )
            && isset( $fn[0], $fn[1] )
            && is_object( $fn[0] )
            && 'reconcile_price' === $fn[1]
            && 'Automattic\WooCommerce\Internal\ScheduledSalePriceReconciler' === get_class( $fn[0] )
        ) {
            $reconciler = $fn[0];

            remove_filter( $tag, $fn, $priority );

            add_filter(
                $tag,
                function ( $price, $product ) use ( $reconciler ) {
                    // Productos de YITH Event Tickets: no reconciliar (provocaría la recursión).
                    if ( $product instanceof WC_Product_Ticket_Event ) {
                        return $price;
                    }
                    return $reconciler->reconcile_price( $price, $product );
                },
                $priority,
                2
            );
            return;
        }
    }
}, 99 );
