<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements \PHPStan\Rules\Rule<\PHPStan\Node\FileNode>
 */
final readonly class ChangedLineManifestRule implements Rule
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $scope->trackValueDependency(ChangedLineManifest::class, $this->manifest->relativePath($scope->getFile()));
        $error = $this->manifest->error();

        return $error === null
            ? []
            : [RuleErrorBuilder::message($error)->line($node->getStartLine())->identifier('aiOlympus.changedLineManifest')->nonIgnorable()->build(),
            ];
    }

}
