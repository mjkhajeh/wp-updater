<?php
namespace TheProduct\Updates;

use MJ\WPUpdater;

class Update extends WPUpdater {
	public static string $TYPE = 'theme';
	public static string $NAME = 'the_product';
	public static string $VERSION = "1.0.0.0";
	public static string $LAST_UPDATE_OPTION = 'the_product_last_updated_version';
	public static string $DIR = "";
	public static string $UPDATE_DIR = "inc/Updates";
	public static string $UPDATE_CLASS = "TheProduct\Updates\V";
	public static string $UPDATE_NOTICE_OPTION = 'the_product_update_notice';
	public static string $UPDATE_LOCK_OPTION = 'the_product_update_lock';

	public static function texts() {
		return [
			'update_notice'		=> __( "A new version of the <strong>%s</strong> is available.", 'the_product' ),
			'installed_version'	=> esc_html__( "Your installed version", 'the_product' ),
			'new_version'		=> esc_html__( "Latest published version", 'the_product' ),
			'see_update'		=> esc_html__( "See updates", 'the_product' ),
			'download'			=> esc_html__( "Direct download new version", 'the_product' ),
		];
	}
}
add_action( 'init', [Update::class, 'run'] );