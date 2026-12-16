<?php

/**
 * @file
 * Autoloader for static analysis (PHPStan, Psalm): Drupal core and vendor
 * from a Drupal site linked at .qualite/drupal, plus the contrib modules this
 * module builds on. Nothing here runs in production.
 */

$root = __DIR__ . '/../.qualite/drupal';
if (!is_file($root . '/vendor/autoload.php')) {
  fwrite(STDERR, "phpstan-bootstrap: no Drupal site at .qualite/drupal\n");
  exit(1);
}
$loader = require $root . '/vendor/autoload.php';
$contrib = $root . '/web/modules/contrib';
$namespaces = [
  'commerce_konnect' => __DIR__ . '/../src',
  'commerce' => $contrib . '/commerce/src',
  'key' => $contrib . '/key/src',
  'entity' => $contrib . '/entity/src',
  'state_machine' => $contrib . '/state_machine/src',
  'address' => $contrib . '/address/src',
  'profile' => $contrib . '/profile/src',
];
foreach (glob($contrib . '/commerce/modules/*', GLOB_ONLYDIR) as $dir) {
  $namespaces['commerce_' . basename($dir)] = $dir . '/src';
}
foreach ($namespaces as $name => $dir) {
  $loader->addPsr4('Drupal\\' . $name . '\\', $dir);
}
require_once $root . '/web/core/includes/bootstrap.inc';
