<?php
namespace InquiryWarden\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A system the kernel starts once, on plugins_loaded.
 */
interface Bootable {

	/** Register the system's hooks. */
	public static function init(): void;
}
