<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

/**
 * Removes only unchanged definitions of renamed or retired agents after a replacement is installed.
 * Unknown versions and user edits remain orphans for manual review.
 */
final class InstallerAgentMigration
{

    private const RENAMES = [
        'apollo' => 'michelangelo',
        'argus' => 'raphael',
        'athena' => 'leonardo',
        'daedalus' => 'krang',
        'hephaestus' => 'donatello',
        'hermes' => 'april',
        'metalhead' => 'krang',
        'splinter' => 'krang',
    ];

    private const RETIRED_AGENTS = [
        'bebop' => 'krang',
        'rocksteady' => 'leonardo',
        'shredder' => 'krang',
    ];

    /**
     * Digests of every released copy of a definition whose name a current agent reuses for a different agent.
     * `splinter` was the orchestrator from 0.1.3 to 0.3.1, so each of those copies must be replaced even without `--force`.
     */
    private const SUPERSEDED_DIGESTS = [
        'splinter.md' => [
            '26de45cf6452c93dd1d6c3409bf03042dfba56c7b23a5fb70a666e4c0d700abe',
            'f33d1a9cc60f5247346575ab9ad359f492efc11a4f7ca7573f9a68848ea98544',
            '097f44b0ae0b3e5667d1c938de9da6940aae8069b6c876a496ebe80eafc959d5',
            '1160e1f4d01ddc15011fbd361889aa84f612aa8413de52551bf224387eb962d5',
            '54e06017b94077799683dcbfed35f63d714bf3417cea1552976b9b59cfd3f5ce',
            'fa629261c902dee2f652baf90ee516eb82e3c086d1bf0f4115bca958e306dde0',
        ],
        'splinter.toml' => [
            'a86ae35b5cd8995d48600b8b19d932333a98b4de8585472f552ea3ffa4c5f659',
            'a8e1cfdd1174399845ca6415d4e1fa2a9852701317fb47f92162d56c45dc4cf5',
            '4c20df3a50d6f0091ba90338dce299d6c9cd19db41445b602da6a179841c4cdf',
        ],
    ];

    private const ORIGINAL_DIGESTS = [
        'apollo.md' => '13658fa9f6fe5291ff34a8ac7bc5bd5ff4a5716173b4beaa4c09938c063f1230',
        'apollo.toml' => '709f2eaeb7b38b23cbc3e3fe8079d29233b32d8ceb5e7e31fb6550e44db72a7f',
        'argus.md' => 'c9dd31780e7d2f6fc73516be6488698593846354cdb5905fe7c91131cd8f709d',
        'argus.toml' => '49cd0e87188baffca0be9685db7704edc18c7aaf4b67f001884e256d7aa3beef',
        'athena.md' => '208412289d4f70cd969aa03dc6af845bd396e947901b4841e1e863392e5c5feb',
        'athena.toml' => '3dc8c5409fc7adae9a11fa379a37cea2afee790fcb34f73fe1a4554092570f07',
        'bebop.md' => [
            '0d9313c34779058635d198c4a1d7b06b22add873a1c3406b4d070828a90b684a',
            '554be8ab85a092d6dada040d9e9aa4d07520a58a62f67dca95f715ece4e08a85',
        ],
        'bebop.toml' => '6ddd8e6e097da720463595a36af7bbf7de03a60b63a83d4b45ffe701d2455f98',
        'daedalus.md' => '6463a4884ba58b2f4e79fe6d5803840865ada6cbe59cfbc648b993ff756f0fbe',
        'daedalus.toml' => '83c93902d783aff3584f47de4f47b70a9146d09ca778ba614ccf09a32967ed64',
        'hephaestus.md' => 'fdd183e10fefd071285f37ff1c41e82209be168b036970e19df9de9020c8d0d0',
        'hephaestus.toml' => 'eee9858bcae47dff44dca2b40f1f1dc08e4aae1e9e7cb1434a6b7a62a261a127',
        'hermes.md' => 'c0d34a62c4a45cbc68beb17384c090fc52a4cec4867be9a718f213fbb03d0ab9',
        'hermes.toml' => '8fa6c6dedc52f922a84a0ad67e84867ee7abdc9791c422577e1fb3830ce0f64b',
        'metalhead.md' => '67eff12a0d4ef0453baeadb9c09b7f9b7fe416d6425615624e2be73cfaf55b14',
        'metalhead.toml' => 'e220e83564abc6b413ae696f27dd4f49a3a4311552a780cda6e0e371ac7be0a0',
        'rocksteady.md' => [
            'ccfeaaf098d2576a175672a2b849b1c6edb9a661d5865fb1a72fbba757e9bac3',
            'f02de8cc683fa7f57f7e1070b7aad73f9fd03b5b6e91291a79390d26abdce1ff',
        ],
        'rocksteady.toml' => '1005a9fdcbaa78f32f76aee004573fd31743c7956cfd00832ffb21116fef78e3',
        'shredder.md' => [
            '06bea5e3749809d242daca4321256ad8b0b21e47af8e0c40c896c56449298555',
            '620cadb5eb65bf9e845a632248fcddf70869fdc25b4cb57a7e49691d9f94fc55',
            '7541818c740784f63d576f947840b9dec21037145d7dc82e2ce76510a1ee97e0',
            '78e3e0d54e2fefa7b36aafdffb0038da1ba5c937e55e2afcc7fa59c0a203abde',
            '94954001bfd257d39256ffa5e48c9d393c7cdbf15201cc77b63f7ee180edc2ea',
            'ecb811cdde62f9997487b922cad14cd669dffc1be2ea05e68411109dffe1faef',
            'f2ded16b7cba7682b4c237cbd18c18b0eb90ee6f933d658caa5a1d3796f11979',
        ],
        'shredder.toml' => [
            '22f4ba1ad837fae254a07f65c990b41812c499165cbe269e76de4e461e17e49a',
            '2aa5e241d440f782b56902a14424f2d2e93de8e1f916640f0b1f25cc8e35f809',
            '2c931097f2ad54eb993816a02f2e62711e868edd035af70b003fe51ea0436252',
            '3a8b8e8d6eb0669be2c5c85fb49409034b83c4c448a656c6924944b8b71ae5d7',
            '5a730dddc7f5efe951499589d4c7c0d0aa7d8aa62b6613c3edfc83f846499f03',
        ],
        'splinter.md' => 'fa629261c902dee2f652baf90ee516eb82e3c086d1bf0f4115bca958e306dde0',
        'splinter.toml' => '4c20df3a50d6f0091ba90338dce299d6c9cd19db41445b602da6a179841c4cdf',
    ];

    private const GENERATED_SHREDDER_DIGESTS = [
        '456c4d3c8112a71ec874823c39c02f744fa1ba257128fdcdf51996c7cb14a67a',
        '5486af423f9a946f1a572f69e9418d8990c317907e08813ffcb8a6703ec0adda',
        '98a64cae292994e9e26999ae3ffd62fd0bf4d7919f4cbdd9bde492674208e507',
        'b7b9489a2b011b3e5b9d12ced109c5e76deda9991a2342f24a398d75293fea3e',
        'b7e57b3e3268736bd309e4af7ff29fa8bd73dc4a45fc5dea1a484f66d28e37dd',
        'c0caf341525d2699cbe634d2ddf1eab565dece8aef33fe1998837a5c85c3167c',
        'c577437cd8e6aca29263a6a259f5e65a2ffc6564423e22cc041e38dad664473e',
        'e1e067fd7c68eecaf78d988fbda0da204b43ebb1e960e34c63052b279998c2fd',
    ];

    public static function removeKnownCopies(string $source, string $target): int
    {
        $extension = match ($source) {
            InstallerPath::resolveAgentsSource() => 'md',
            InstallerPath::resolveCodexAgentsSource() => 'toml',
            default => null,
        };

        if ($extension === null || is_link($target) || is_link(dirname($target))) {
            return 0;
        }

        $removed = 0;

        foreach (self::RENAMES + self::RETIRED_AGENTS as $previous => $current) {
            $filename = $previous . '.' . $extension;
            $oldTarget = $target . '/' . $filename;
            $replacement = $current . '.' . $extension;

            if (self::isRemovableCopy($source, $target, $filename, $replacement)) {
                $removed += (int) unlink($oldTarget);
            }
        }

        return $removed;
    }

    public static function removeKnownGeneratedShredder(string $target, string $replacement): int
    {
        $retired = $target . '/agents/shredder.md';
        $installed = $target . '/agents/krang.md';

        if (is_link($retired) || !is_file($retired) || is_link($installed) || !is_file($installed)) {
            return 0;
        }

        if (file_get_contents($installed) !== $replacement) {
            return 0;
        }

        if (!in_array(self::digest($retired), self::GENERATED_SHREDDER_DIGESTS, strict: true)) {
            return 0;
        }

        return (int) unlink($retired);
    }

    /**
     * True when `$target` is an unmodified copy of a superseded definition whose name a current agent reuses.
     * A symlink or a user-edited file is never superseded, so it stays.
     */
    public static function isSupersededCopy(string $relativePath, string $target): bool
    {
        if (!self::isReusedName($relativePath)) {
            return false;
        }

        if (is_link($target) || !is_file($target)) {
            return false;
        }

        return in_array(self::digest($target), self::SUPERSEDED_DIGESTS[basename($relativePath)], strict: true);
    }

    public static function isReusedName(string $relativePath): bool
    {
        return isset(self::SUPERSEDED_DIGESTS[basename($relativePath)]);
    }

    private static function replacementIsCurrent(string $source, string $target, string $replacement): bool
    {
        $installed = $target . '/' . $replacement;

        return is_file($installed) && self::digest($installed) === self::digest($source . '/' . $replacement);
    }

    private static function isRemovableCopy(string $source, string $target, string $filename, string $replacement): bool
    {
        if (!is_file($target . '/' . $replacement) || is_file($source . '/' . $filename)) {
            return false;
        }

        if (isset(self::RETIRED_AGENTS[pathinfo($filename, PATHINFO_FILENAME)]) && !self::replacementIsCurrent($source, $target, $replacement)) {
            return false;
        }

        return self::isUnmodifiedPackageFile($target . '/' . $filename, $source . '/' . $filename, (array) self::ORIGINAL_DIGESTS[$filename]);
    }

    /**
     * @param list<string> $digests
     */
    private static function isUnmodifiedPackageFile(string $target, string $previousSource, array $digests): bool
    {
        if (is_link($target)) {
            return readlink($target) === $previousSource;
        }

        if (!is_file($target)) {
            return false;
        }

        return in_array(self::digest($target), $digests, strict: true);
    }

    private static function digest(string $target): string
    {
        return hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($target)));
    }

}
