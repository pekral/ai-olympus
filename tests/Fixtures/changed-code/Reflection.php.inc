<?php
final class PublicFixture { public static function execute(): void {} }
final class PrivateFixture { private static function execute(): void {} }
function inspectReflection(): void {
    $class = new ReflectionClass(PublicFixture::class);
    $class->getMethod('execute')->invoke(null);
    $method = $class->getMethod('execute');
    $class = null;
    $method->invoke(null);
    $historical = new ReflectionClass(PrivateFixture::class);
    $historical->getMethod('execute')->invoke(null);
}
