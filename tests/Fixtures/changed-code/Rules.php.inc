<?php

final class Subject
{
    private const SECRET = 'secret';
    private string $secret = '';
    protected string $inherited = '';
    public string $visible = '';

    private function hidden(): int { return 1; }
    public function open(): int { return 2; }
}

function inspectSubject(Subject $subject, string $unknown): void
{
    (new ReflectionMethod($subject, 'hidden'))->invoke($subject); // private
    (new ReflectionProperty(Subject::class, 'secret'))->getValue($subject); // private
    $class = new ReflectionClass($subject);
    $class->getProperty('secret')->getValue($subject); // private
    $class->getMethod('hidden')->invoke($subject); // private
    Closure::bind(fn () => $this->secret, $subject, Subject::class); // private
    (fn () => $this->hidden())->bindTo($subject, Subject::class); // private
    (fn () => $this->secret)->call($subject); // private
    Closure::bind(fn () => $this->visible, $subject, Subject::class);
    Closure::bind(fn () => $this->inherited, $subject, Subject::class);
    Closure::bind(fn () => $this->missing, $subject, Subject::class);
    (new ReflectionMethod($subject, 'open'))->invoke($subject);
    (new ReflectionProperty($subject, 'inherited'))->getValue($subject);
    $class->getMethod($unknown);
    $class->getReflectionConstant('SECRET')->getValue(); // private
    (new ReflectionClassConstant(Subject::class, 'SECRET'))->getValue(); // private
    Closure::bind(static fn () => self::SECRET, null, Subject::class); // private
    Closure::bind(static fn () => $subject->hidden(), null, Subject::class); // private
    Closure::bind(static fn () => Other::SECRET, null, Subject::class);
    Closure::bind(static fn () => $subject->{$unknown}, null, Subject::class);
    Closure::bind(fn () => $this->secret, $subject, $unknown);
    Closure::bind(fn () => $this->secret, $subject);
    Closure::bind(fn () => $this->secret, null, Subject::class);
    Closure::bind(static function () use ($subject) { return $subject->hidden(); }, null, Subject::class); // private
    Closure::bind(static fn ($subject) => $subject->hidden(), null, Subject::class);
    Closure::bind(static fn () => $subject->other->hidden(), null, Subject::class);
    Closure::bind(fn () => new class { public function get() { return $this->secret; } }, $subject, Subject::class);
    $reader = fn () => $this->secret;
    $reader->call($subject); // private
    $read = fn () => $this->secret;
    ($read->bindTo($subject, Subject::class))(); // private
    $choose = fn () => $this->visible;
    if ($unknown) {
        $choose = fn () => $this->secret;
    }
    strlen((string) $choose->call($subject));
    $public = fn () => $this->visible;
    Closure::bind($public, $subject, Subject::class);
    $shadowed = fn () => $this->secret;
    $shadowed = fn () => $this->visible;
    $shadowed->call($subject);
    $subject->getProperty('secret');
    $subject->getValue();
    ReflectionMethod::createFromMethodName('MissingClass::missing');
    $class->getMethod('missing')->invoke($subject);
    $subject->bindTo($subject);
    (new ReflectionMethod('Subject::open'))->invoke($subject);
    ReflectionMethod::createFromMethodName('Subject::hidden')->invoke($subject); // private
    $selected = new reflectionmethod('Subject::hidden');
    $selected->invoke($subject); // private
    $selected->setAccessible(true); // private
    $selected->setAccessible(false);
    $selected->isPrivate();
    $class->getProperty('secret')->getName();
    new ReflectionMethod(...$unknown);
}

$unknownSource = static fn () => 'plain';
$unknownSource->bindTo(null, Subject::class);
final readonly class Coordinates
{
    public function __construct(public int $x, public int $y, public int $z, public int $time, public int $weight)
    {
        if ($weight < 0) { throw new DomainException(); }
    }
    public static function from(int $x, int $y, int $z, int $time, int $weight): self {
        return new self($x, $y, $z, $time, $weight);
    }
    public function withCoordinates(int $x, int $y, int $z, int $time, int $weight): self {
        return new self($x, $y, $z, $time, $weight);
    }
    public function withDefaults(): self { return $this->withCoordinates(0, 0, 0, 0, 0); }
    public function format(): string { return sprintf('%d', $this->time); }
    public static function fromInput(int $x, int $y, int $z, int $time, int $other): self { // long
        return new self($x, $y, $z, $time, $other);
    }
}

final class Collaborator
{
    public function run(): void { echo 'work'; }
}
final class Work
{
    public function __construct(public int $x, public int $y, public int $z, public int $time, public Collaborator $other) {} // long
}
final class SideEffect
{
    public function __construct(public int $x, public int $y, public int $z, public int $time, public int $weight) { // long
        file_put_contents('somewhere', '');
    }
}

function five($a, $b, $c, $d, ...$rest) {} // long
$closure = function ($a, $b, $c, $d, $e) {}; // long
$arrow = fn ($a, $b, $c, $d, $e) => 1; // long
function four($a, $b, $c, ...$rest) {}

class Listener
{
    public function handle($a, $b, $c, $d, $e) {}
    public function helper($a, $b, $c, $d, $e) {} // long
}

enum Kind { case One; }
interface Gateway { }
final class Money
{
    public function __construct(public int $value) {}
    public function getValue(): int { return $this->value; }
}
final class Composite
{
    public function __construct(public ?Money $amount, public Kind $kind, public string|int $reference, public ?self $next, public DateTimeImmutable $day) {}
    public function date(): string { return $this->day->format('Y'); }
    public function isPositive(): bool { return $this->hasAmount(); }
    private function hasAmount(): bool { return $this->amount !== null; }
    public static function from($amount, $kind, $reference, $next, $day) {
        return new self($amount, $kind, $reference, $next, $day);
    }
}
final class UsesGateway
{
    public function __construct(public Gateway|string $gateway, public int $b, public int $c, public int $d, public int $e) {} // long
}
final class UnknownArgument
{
    public function __construct(public UnknownType $a, public int $b, public int $c, public int $d, public int $e) {} // long
}
final class WritesState
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public function save(): void { $this->a = 1; }
}
final class WritesFromConstructor
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        $this->a = 2;
    }
}
final class DoesWork
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        self::save();
    }
    private static function save(): void { echo 'saved'; }
}
final class CreatesService
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        new Collaborator();
    }
}
class MoreThanContract implements Contract
{
    public function fixed($a, $b, $c, $d, $e, $extra = null) {} // long
}

class LocalParent
{
    public function configurable($a, $b, $c, $d, $e) {} // long
}
class Child extends LocalParent
{
    public function configurable($a, $b, $c, $d, $e) {} // long
}
final class Copyable
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {}
    public function withValues($a, $b, $c, $d, $e): self {
        $copy = clone $this;
        $copy->a = $a;
        return $copy;
    }
}
final class PrivateDynamic
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        new $a();
    }
}
final class StaticCalculator
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public static function calculate() { return 12; }
}

final class InvokesUnknownOperation
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        $this->{$a}();
    }
}
final class UsesExternalProperty
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        $a->service->run();
    }
}
final class ContainsOpaqueObject
{
    public function __construct(public stdClass $a, public int $b, public int $c, public int $d, public int $e) {} // long
}
trait LabelAccessor
{
    public function label(): string { return (string) $this->a; }
}
class DataBase
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {}
}
final class ChildData extends DataBase
{
    use LabelAccessor;
    public static function from($a, $b, $c, $d, $e): self { return new self($a, $b, $c, $d, $e); }
}
final class MutableCollection extends ArrayObject
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
}
final class SharedInstance
{
    private static self $instance;
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public static function lookup($a, $b, $c, $d, $e): self { return self::$instance; } // long
}
final class WritesRemotely
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) { // long
        Collaborator::notify();
    }
}

final class JsonCoordinates implements JsonSerializable
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {}
    public function jsonSerialize(): array { return (array) $this; }
}
final class ArrayCoordinates implements Arrayable
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {}
    public function toArray(): array { return (array) $this; }
}
final class WritesSerialization implements JsonSerializable
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public function jsonSerialize(): array { file_put_contents('coordinates.json', ''); return (array) $this; }
}
final class SimilarSerializer
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public function jsonSerialize(): array { return (array) $this; }
}
final class JsonWithExtraOperation implements JsonSerializable
{
    public function __construct(public int $a, public int $b, public int $c, public int $d, public int $e) {} // long
    public function jsonSerialize(): array { return [$this->a]; }
    public function unrelated(): array { return (array) $this; }
}
