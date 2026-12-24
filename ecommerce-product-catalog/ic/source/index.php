<?php
/**
 * Source documents shared module bootstrap.
 *
 * Pure PHP helpers shared by the AI service and the AI client: schema
 * canonicalization, units, numbers, text folds, identity normalization,
 * `loc` locations, identifier co-location, the evidence verifier, facts-cache
 * keys and the fact classifier. No WordPress API, billing, HTTP or prompt code
 * lives here.
 *
 * A host may ship only part of the module: the AI client in EPC carries the
 * classes its source paths use and leaves out the service-only ones (locator,
 * co-location, verifier, facts-cache keys). Each file is loaded only when it is
 * present, so a partial copy loads without a warning, and a full copy loaded
 * later (impleCode AI) still supplies the classes the first copy lacked.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Units', false ) && is_file( __DIR__ . '/class-ic-source-units.php' ) ) {
	require_once __DIR__ . '/class-ic-source-units.php';
}
if ( ! class_exists( 'IC_Source_Text', false ) && is_file( __DIR__ . '/class-ic-source-text.php' ) ) {
	require_once __DIR__ . '/class-ic-source-text.php';
}
if ( ! class_exists( 'IC_Source_Numbers', false ) && is_file( __DIR__ . '/class-ic-source-numbers.php' ) ) {
	require_once __DIR__ . '/class-ic-source-numbers.php';
}
if ( ! class_exists( 'IC_Source_Schema', false ) && is_file( __DIR__ . '/class-ic-source-schema.php' ) ) {
	require_once __DIR__ . '/class-ic-source-schema.php';
}
if ( ! class_exists( 'IC_Source_Identity', false ) && is_file( __DIR__ . '/class-ic-source-identity.php' ) ) {
	require_once __DIR__ . '/class-ic-source-identity.php';
}
if ( ! class_exists( 'IC_Source_Locator', false ) && is_file( __DIR__ . '/class-ic-source-locator.php' ) ) {
	require_once __DIR__ . '/class-ic-source-locator.php';
}
if ( ! class_exists( 'IC_Source_Colocation', false ) && is_file( __DIR__ . '/class-ic-source-colocation.php' ) ) {
	require_once __DIR__ . '/class-ic-source-colocation.php';
}
if ( ! class_exists( 'IC_Source_Verifier', false ) && is_file( __DIR__ . '/class-ic-source-verifier.php' ) ) {
	require_once __DIR__ . '/class-ic-source-verifier.php';
}
if ( ! class_exists( 'IC_Source_Keys', false ) && is_file( __DIR__ . '/class-ic-source-keys.php' ) ) {
	require_once __DIR__ . '/class-ic-source-keys.php';
}
if ( ! class_exists( 'IC_Source_Classifier', false ) && is_file( __DIR__ . '/class-ic-source-classifier.php' ) ) {
	require_once __DIR__ . '/class-ic-source-classifier.php';
}
