<?php
/*
	Plugin Name: Photo Privacy
	Plugin URI: https://github.com/alexadams6ix/q2a-photo-privacy
	Plugin Description: Takes the GPS position and the camera's other notes out of uploaded photos, and turns sideways phone photos upright
	Plugin Version: 1.0.0
	Plugin Date: 2026-12-29
	Plugin Author: Imagera
	Plugin Author URI: https://imagera.ai
	Plugin License: MIT
	Plugin Minimum Question2Answer Version: 1.8
	Plugin Minimum PHP Version: 7.2
*/

if (!defined('QA_VERSION')) { // don't allow this page to be requested directly from browser
	header('Location: ../../');
	exit;
}

require_once __DIR__ . '/qa-photo-cleaner.php';
require_once __DIR__ . '/qa-photo-privacy-apply.php';

qa_register_plugin_overrides('qa-photo-privacy-overrides.php');
qa_register_plugin_module('module', 'qa-photo-privacy-admin.php', 'qa_photo_privacy_admin', 'Photo Privacy');
