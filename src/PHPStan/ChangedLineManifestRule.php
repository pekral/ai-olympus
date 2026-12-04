<?php

declare(strict_types=1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<FileNode> */
final class ChangedLineManifestRule implements Rule
{
    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $error = $this->manifest->error();

        return $error === null ? [] : [RuleErrorBuilder::message($error)->identifier('aiOlympus.changedLineManifest')->nonIgnorable()->build()];
    }
}
