<?php
class Calculate implements Contract {
    public function __construct($a, $b, $c, $d, $e) {}
    public function __invoke($a, $b, $c, $d, $e) {}
    public function fixed($a, $b, $c, $d, $e) {}
    public function diagnostic(Subject $target) { return new ReflectionMethod($target, 'hidden'); }
}
