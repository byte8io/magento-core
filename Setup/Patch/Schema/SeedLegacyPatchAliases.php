<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\Core\Setup\Patch\Schema;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\PatchHistory;
use Magento\Framework\Setup\Patch\PatchInterface;
use Magento\Framework\Setup\Patch\PatchReader;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Psr\Log\LoggerInterface;

/**
 * Marks renamed Byte8 patches as applied when their SoftCommerce alias already is.
 *
 * Magento 2.4.6 and 2.4.7 register a patch's aliases in patch_list only AFTER the
 * patch has run, so on a SoftCommerce → Byte8 upgrade every renamed patch runs a
 * second time and the destructive ones (table clean-ups, config path moves) wipe
 * live data. Magento 2.4.8 checks aliases up front; there this patch is a no-op.
 *
 * This is a schema patch in Byte8_Core because schema patches run before any data
 * patch and Byte8_Core precedes every other Byte8 module in the load order, which
 * puts it in front of all patches it needs to protect. It walks every Byte8 module,
 * reads the aliases of each schema and data patch, and inserts the Byte8 class name
 * into patch_list wherever one of its aliases is already recorded.
 */
class SeedLegacyPatchAliases implements SchemaPatchInterface
{
    private const MODULE_PREFIX = 'Byte8_';

    /**
     * @param SchemaSetupInterface $schemaSetup
     * @param PatchHistory $patchHistory
     * @param ModuleListInterface $moduleList
     * @param ComponentRegistrar $componentRegistrar
     * @param ObjectManagerInterface $objectManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly SchemaSetupInterface $schemaSetup,
        private readonly PatchHistory $patchHistory,
        private readonly ModuleListInterface $moduleList,
        private readonly ComponentRegistrar $componentRegistrar,
        private readonly ObjectManagerInterface $objectManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        foreach ($this->collectAliases() as $patchName => $aliases) {
            if ($this->patchHistory->isApplied($patchName)) {
                continue;
            }

            foreach ($aliases as $alias) {
                if ($this->patchHistory->isApplied($alias)) {
                    $this->patchHistory->fixPatch($patchName);
                    $this->logger->info(
                        sprintf('Byte8_Core: marked %s as applied (alias %s found in patch_list)', $patchName, $alias)
                    );
                    break;
                }
            }
        }

        return $this;
    }

    /**
     * Patch class name => declared aliases, for every schema and data patch of
     * every enabled Byte8 module that declares at least one alias.
     *
     * @return array<string, string[]>
     */
    public function collectAliases(): array
    {
        $result = [];
        $moduleDataSetup = $this->objectManager->get(ModuleDataSetupInterface::class);

        foreach ($this->moduleList->getNames() as $moduleName) {
            if (strncmp($moduleName, self::MODULE_PREFIX, strlen(self::MODULE_PREFIX)) !== 0) {
                continue;
            }

            foreach (['schema' => ['schemaSetup' => $this->schemaSetup], 'data' => ['moduleDataSetup' => $moduleDataSetup]] as $type => $arguments) {
                $reader = $this->objectManager->create(PatchReader::class, [
                    'componentRegistrar' => $this->componentRegistrar,
                    'type' => $type
                ]);

                foreach ($reader->read($moduleName) as $patchName) {
                    if ($patchName === self::class) {
                        continue;
                    }

                    $aliases = $this->readAliases($patchName, $arguments);
                    if ($aliases) {
                        $result[$patchName] = $aliases;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param string $patchName
     * @param array $arguments
     * @return string[]
     */
    private function readAliases(string $patchName, array $arguments): array
    {
        if (!class_exists($patchName)) {
            return [];
        }

        try {
            $patch = $this->objectManager->create('\\' . $patchName, $arguments);
        } catch (\Throwable $e) {
            $this->logger->warning(
                sprintf('Byte8_Core: could not instantiate %s to read its aliases: %s', $patchName, $e->getMessage())
            );
            return [];
        }

        if (!$patch instanceof PatchInterface) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $patch->getAliases() ?? []),
            static fn (string $alias): bool => $alias !== ''
        ));
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
