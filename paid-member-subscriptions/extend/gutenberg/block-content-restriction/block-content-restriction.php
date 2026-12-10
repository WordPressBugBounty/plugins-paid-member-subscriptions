<?php

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

function pms_render_blocks( $block_content, $block ) {
    $block_attrs = isset( $block['attrs']['pmsContentRestriction'] ) ? $block['attrs']['pmsContentRestriction'] : null;

    if ( !isset( $block_attrs ) ) {
        return $block_content;
    }

    $block_attrs = wp_parse_args( $block_attrs, array(
        'subscription_plans'        => array(),
        'display_to'                => 'all',
        'not_subscribed'            => false,
        'show_logged_out'           => false,
        'enable_message_logged_in'  => false,
        'enable_message_logged_out' => false,
        'message_logged_in'         => '',
        'message_logged_out'        => '',
    ) );

    // Abort if:
    // the block is to be displayed to all users or
    // the current block is the Content Restriction Start block
    if ( $block_attrs['display_to'] === 'all' || $block['blockName'] === 'pms/content-restriction-start' ) {
        return $block_content;
    }

	if ( is_array( $block_attrs['subscription_plans'] ) ){
		$block_attrs['subscription_plans'] = implode(",", $block_attrs['subscription_plans']);
	}

    // Map the block content restriction settings to the pms-restrict shortcode parameters
    $atts = array(
            'subscription_plans'    => !empty( $block_attrs['subscription_plans'] ) ? $block_attrs['subscription_plans'] : '',
            'display_to'            => !empty( $block_attrs['not_subscribed'] ) ? 'not_subscribed' : $block_attrs['display_to'],
            'show_logged_out'       => !empty( $block_attrs['not_subscribed'] ) && !empty( $block_attrs['show_logged_out'] ) ? 'true' : '',
            'message'               => $block_attrs['display_to'] === 'not_logged_in'
                ? ( !empty( $block_attrs['enable_message_logged_out'] ) ? $block_attrs['message_logged_out'] : '' )
                : ( !empty( $block_attrs['enable_message_logged_in'] )  ? $block_attrs['message_logged_in']  : '' ),
        );

    return '<div>' . PMS_Shortcodes::restrict_rendered_content( $atts, $block_content ) . '</div>';
}
add_filter( 'render_block', 'pms_render_blocks', 10, 2 );

// excerpt_remove_blocks() renders only the leaves of wrapper blocks, so render_block never runs for a restricted wrapper
add_filter( 'content_pagination', 'pms_hide_restricted_blocks_from_excerpt', 999, 2 );
function pms_hide_restricted_blocks_from_excerpt( $pages, $post ) {
    if ( !doing_filter( 'get_the_excerpt' ) ) {
        return $pages;
    }

    foreach ( $pages as $index => $page ) {
        if ( strpos( $page, 'pmsContentRestriction' ) === false ) {
            continue;
        }

        $stripped = false;
        $blocks   = pms_strip_hidden_blocks_content( parse_blocks( $page ), $stripped );

        if ( $stripped ) {
            $pages[ $index ] = serialize_blocks( $blocks );
        }
    }

    return $pages;
}

function pms_strip_hidden_blocks_content( $blocks, &$stripped ) {
    foreach ( $blocks as $index => $block ) {
        if ( pms_is_block_hidden( $block ) ) {
            $blocks[ $index ]['innerBlocks']  = array();
            $blocks[ $index ]['innerHTML']    = '';
            $blocks[ $index ]['innerContent'] = array();
            $stripped = true;
        } elseif ( !empty( $block['innerBlocks'] ) ) {
            $blocks[ $index ]['innerBlocks'] = pms_strip_hidden_blocks_content( $block['innerBlocks'], $stripped );
        }
    }

    return $blocks;
}

function pms_is_block_hidden( $block ) {
    $visibility_probe = 'pms-block-visibility-probe';

    return strpos( pms_render_blocks( $visibility_probe, $block ), $visibility_probe ) === false;
}

/**
 * The Content Restriction Start and End blocks save [pms-restrict] and [/pms-restrict] as text. Post content and
 * block widgets get do_shortcode() after their blocks render, which expands the pair. A synced pattern or a
 * registered pattern rendered anywhere else gets no such pass: block templates and template parts run
 * do_shortcode() before do_blocks(). There a denied viewer's region is skipped while the blocks render.
 */
final class PMS_Content_Restriction_Block_Pair {

    const PROBE = 'pms-block-visibility-probe';

    private static $awaiting_core_shortcodes = 0;

    private static $hidden = 0;

    private static $shown = 0;

    // The dynamic block that was rendering when the open regions of each kind began. A region without its End ends with it
    private static $hidden_owner = null;

    private static $shown_owner = null;

    public static function before_core_shortcodes( $content ) {
        self::$awaiting_core_shortcodes++;

        return $content;
    }

    public static function after_core_shortcodes( $content ) {
        self::$awaiting_core_shortcodes--;

        return $content;
    }

    public static function pre_render_block( $pre_render, $parsed_block ) {
        // render_block() also takes hand-built blocks, which can lack these keys
        $name = isset( $parsed_block['blockName'] ) ? $parsed_block['blockName'] : null;
        $html = isset( $parsed_block['innerHTML'] ) && is_string( $parsed_block['innerHTML'] ) ? $parsed_block['innerHTML'] : '';

        // Core prints nothing for a block with this value, so its tag would not reach the page either
        $is_live = ! isset( $parsed_block['attrs']['metadata']['blockVisibility'] ) || false !== $parsed_block['attrs']['metadata']['blockVisibility'];
        $tag     = $is_live && $name === 'pms/content-restriction-start' ? self::opening_tag( $html ) : null;
        $is_end  = $is_live && $name === 'pms/content-restriction-end' && strpos( $html, '[/pms-restrict]' ) !== false;

        if ( self::$awaiting_core_shortcodes > 0 || ( self::$hidden === 0 && null === $tag && ! $is_end ) ) {
            return $pre_render;
        }

        if ( self::$hidden > 0 ) {
            if ( null !== $tag ) {
                self::$hidden++;
            } elseif ( $is_end ) {
                self::$hidden--;
            }

            return '';
        }

        if ( $is_end ) {
            if ( self::$shown === 0 ) {
                return $pre_render;
            }

            self::$shown--;

            return str_replace( '[/pms-restrict]', '', $html );
        }

        // Nothing would end an unclosed region, so a pair rendered outside any block stays as it is
        if ( null === WP_Block_Supports::$block_to_render ) {
            return $pre_render;
        }

        $out = do_shortcode( $tag . self::PROBE . '[/pms-restrict]' );

        if ( strpos( $out, self::PROBE ) !== false ) {
            if ( self::$shown === 0 ) {
                self::$shown_owner = WP_Block_Supports::$block_to_render;
            }

            self::$shown++;

            return str_replace( $tag, '', $html );
        }

        self::$hidden       = 1;
        self::$hidden_owner = WP_Block_Supports::$block_to_render;

        return str_replace( $tag, $out, $html );
    }

    public static function render_block( $block_content, $block ) {
        if ( self::is_same_block( self::$hidden_owner, $block ) ) {
            self::$hidden       = 0;
            self::$hidden_owner = null;
        }

        if ( self::is_same_block( self::$shown_owner, $block ) ) {
            self::$shown       = 0;
            self::$shown_owner = null;
        }

        return $block_content;
    }

    private static function is_same_block( $owner, $block ) {
        if ( null === $owner || ! isset( $owner['blockName'], $block['blockName'] ) || $owner['blockName'] !== $block['blockName'] ) {
            return false;
        }

        return ( isset( $owner['attrs'] ) ? $owner['attrs'] : array() ) == ( isset( $block['attrs'] ) ? $block['attrs'] : array() );
    }

    private static function opening_tag( $html ) {
        if ( ! preg_match( '/' . get_shortcode_regex( array( 'pms-restrict' ) ) . '/', $html, $match ) ) {
            return null;
        }

        // An escaped tag, or one closed inside the block, is not the saved markup of a Start block
        if ( '' !== $match[1] || strpos( $match[0], '[/pms-restrict]' ) !== false ) {
            return null;
        }

        return $match[0];
    }
}
foreach ( array( 'the_content', 'widget_block_content' ) as $pms_hook ) {
    add_filter( $pms_hook, array( 'PMS_Content_Restriction_Block_Pair', 'before_core_shortcodes' ), PHP_INT_MIN );
    // Core's do_shortcode() is registered at 11 before any plugin loads, so this runs right after it
    add_filter( $pms_hook, array( 'PMS_Content_Restriction_Block_Pair', 'after_core_shortcodes' ), 11 );
}
// Last, so that no other callback renders a block of a hidden region
add_filter( 'pre_render_block', array( 'PMS_Content_Restriction_Block_Pair', 'pre_render_block' ), PHP_INT_MAX, 2 );
add_filter( 'render_block', array( 'PMS_Content_Restriction_Block_Pair', 'render_block' ), 10, 2 );

/**
 * Adds the `pmsContentRestriction` attribute to all blocks
 */
add_action( 'wp_loaded', 'pms_add_custom_attributes_to_blocks', 199 );
function pms_add_custom_attributes_to_blocks() {

	$registered_blocks = WP_Block_Type_Registry::get_instance()->get_all_registered();

	foreach( $registered_blocks as $name => $block ) {

		$block->attributes['pmsContentRestriction'] = array(
			'type'    => 'object',
            'properties' => array(
                'subscription_plans' => array(
                    'type' => 'array',
                ),
                'display_to' => array(
                    'type' => 'string',
                ),
                'not_subscribed' => array(
                    'type' => 'boolean',
                ),
                'show_logged_out' => array(
                    'type' => 'boolean',
                ),
                'enable_message_logged_in' => array(
                    'type' => 'boolean',
                ),
                'enable_message_logged_out' => array(
                    'type' => 'boolean',
                ),
                'message_logged_in' => array(
                    'type' => 'string',
                ),
                'message_logged_out' => array(
                    'type' => 'string',
                ),
                'panel_open' => array(
                    'type' => 'boolean',
                ),
            ),
			'default' => array(
                'subscription_plans'       => array(),
                'display_to'               => 'all',
                'not_subscribed'           => false,
                'show_logged_out'          => false,
                'enable_message_logged_in' => false,
                'enable_message_logged_out'=> false,
                'message_logged_in'        => '',
                'message_logged_out'       => '',
                'panel_open'               => false,
            ),
		);
	}

}
