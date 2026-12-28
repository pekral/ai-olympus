<?php
function historical($a, $b, $c, $d, $e) { return 1; }
function touched($a, $b, $c, $d, $e) {
    // deleted body line
    return 42;
}
function previouslySelected(Subject $subject): void {
    $method = new ReflectionMethod($subject, 'hidden');
    $method->getName();
}
function changedSources(Subject $subject): void {
    $method = new ReflectionMethod($subject, 'open'); // switch method
    $method->getDeclaringClass();
    $alias = $method;
    $alias->invoke($subject);
    $reader = fn () => $this->visible; // switch property
    $reader->call($subject);
    $staticReader = fn () => $this->visible; // switch property
    Closure::bind($staticReader, $subject, Subject::class);
    $history = new ReflectionMethod($subject, 'hidden');
    $history->invoke($subject);
    $oldReader = fn () => $this->secret;
    $oldReader->call($subject);
    $metadata = new ReflectionMethod($subject, 'open'); // switch method
    $metadata->getName();
    $discarded = new ReflectionMethod($subject, 'open'); // switch method
    $discarded = new ReflectionMethod($subject, 'open');
    $discarded->invoke($subject);
    (new ReflectionMethod($subject, 'hidden'))->invoke($subject);
    $borrowed = $history;
    unknownConsumer($borrowed);
    $borrowed->invoke($subject);
    $capture = function () use ($history, $subject) { $history->invoke($subject); };
}
