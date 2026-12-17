<?php

declare(strict_types=1);

namespace Lyrasoft\Security\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Stecman\Component\Symfony\Console\BashCompletion\CompletionContext;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;
use Windwalker\Database\Schema\Ddl\Column;
use Windwalker\Database\Schema\Ddl\Constraint;
use Windwalker\Database\Schema\Ddl\Index;
use Windwalker\Filesystem\Filesystem;
use Windwalker\Filesystem\Path;
use Windwalker\ORM\Attributes\Table;

#[CommandWrapper(
    description: 'Export DB schema to YAML file.',
)]
class DbYamlCommand extends DbExcelCommand
{
    private InputDefinition $definition;

    public function configure(Command $command): void
    {
        $command->addArgument(
            'tables',
            InputArgument::IS_ARRAY,
            'The table names to export.',
        );

        $command->addOption(
            'output',
            '0',
            InputOption::VALUE_REQUIRED,
            'The output path',
            null,
        );

        $command->addOption(
            'connection',
            'c',
            InputOption::VALUE_REQUIRED,
            'The db connection to use',
            null,
        );

        $command->addOption(
            'def-lang',
            'l',
            InputOption::VALUE_REQUIRED,
            'Use default language',
            'en-US',
        );

        $command->addOption(
            'pkg',
            'p',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Export each package src/Entity tables to its own file.',
            [],
        );

        $this->definition = $command->getDefinition();
    }

    public function execute(IOInterface $io): int
    {
        $chooseTables = $io->getArgument('tables');
        $outputName = sprintf('DbSchema-%s.yml', $this->app->getAppName());
        $output = $io->getOption('output') ?: 'tmp/' . $outputName;
        $useDefDesc = $io->getOption('def-lang');

        Filesystem::mkdir(dirname($output));

        if (is_dir($output)) {
            $output .= '/' . $outputName;
        }

        $output = Path::realpath($output);
        $db = $this->databaseManager->get($io->getOption('connection'));
        $packages = (array) $io->getOption('pkg');

        if ($packages !== []) {
            $databaseTables = $db->getSchemaManager()->getTables();
            $knownTables = array_fill_keys(array_keys($databaseTables), true);

            foreach ($packages as $package) {
                $entityTables = $this->getPackageEntityTables($package);
                $missingTables = array_diff($entityTables, array_keys($knownTables));

                if ($missingTables !== []) {
                    throw new \UnexpectedValueException(
                        sprintf(
                            'Package "%s" entities reference tables not found in the selected database: %s.',
                            $package,
                            implode(', ', $missingTables),
                        ),
                    );
                }

                $tables = $chooseTables
                    ? array_values(array_intersect($entityTables, $chooseTables))
                    : $entityTables;
                $packageOutputName = sprintf('DbSchema-%s.yml', str_replace('/', '-', $package));
                $packageOutput = $this->getPackageOutputPath($io->getOption('output'), $packageOutputName, count($packages) > 1);
                $this->writeSchema($packageOutput, $this->buildSchema($db, $tables, $useDefDesc), $io);
            }

            return 0;
        }

        $schema = $this->buildSchema($db, $chooseTables, $useDefDesc);
        $this->writeSchema($output, $schema, $io);

        return 0;
    }

    protected function buildSchema(\Windwalker\Database\DatabaseAdapter $db, array $chooseTables, mixed $useDefDesc): array
    {
        $schema = [];

        foreach ($db->getSchemaManager()->getTables() as $table) {
            if ($chooseTables && !in_array($table->tableName, $chooseTables, true)) {
                continue;
            }

            $definition = [];
            $tableDescription = $this->handleTableDescription($table->tableName, $useDefDesc);

            if ($tableDescription !== '') {
                $definition['description'] = $tableDescription;
            }

            $tableManager = $db->getTableManager($table->tableName);
            $columns = $tableManager->getColumns(true, true);
            $keys = $this->buildKeys($tableManager->getConstraints(true, true), $tableManager->getIndexes(true, true), $columns);
            $columnDefinitions = [];

            foreach ($columns as $column) {
                $type = $this->getDataTypeValue($column);
                $length = $this->getLengthValue($column);

                $columnDefinition = [
                    'type' => $length !== null && $length !== '' ? $type . '(' . $length . ')' : $type,
                ];

                if ($this->shouldExportNullable($column)) {
                    $columnDefinition['nullable'] = true;
                }

                if ($column->getNumericUnsigned()) {
                    $columnDefinition['signed'] = false;
                }

                if (
                    $column->isAutoIncrement()
                    && in_array($column->getDataType(), ['int', 'integer', 'bigint'], true)
                ) {
                    if (($keys['primary'] ?? null) === $column->columnName) {
                        $columnDefinition['primary'] = true;
                        unset($keys['primary']);
                    }

                    $columnDefinition['serial'] = true;
                }

                $default = $this->getDefaultValue($column);

                if ($default !== null && $default !== '') {
                    $columnDefinition['default'] = $default;
                }

                $description = $column->getComment() ?? '';
                $enumMarker = ' - enum:';
                $enumPosition = strrpos($description, $enumMarker);

                if ($enumPosition !== false) {
                    $enum = substr($description, $enumPosition + strlen($enumMarker));
                    $description = substr($description, 0, $enumPosition);
                } elseif (str_starts_with($description, 'enum:')) {
                    $enum = substr($description, strlen('enum:'));
                    $description = '';
                } else {
                    $enum = '';
                }

                if ($enum !== '') {
                    $columnDefinition['enum'] = $enum;
                }

                if ($useDefDesc) {
                    $description = $this->handleDefaultColumnDescription($column->columnName, $useDefDesc)
                        ?: $description;
                }

                if ($description !== '') {
                    $columnDefinition['description'] = $description;
                }

                $columnDefinitions[$column->columnName] = $columnDefinition;
            }

            $definition['columns'] = $columnDefinitions;

            if ($keys !== []) {
                $definition['keys'] = $keys;
            }

            $schema[$table->tableName] = $definition;
        }

        return $schema;
    }

    protected function getPackageEntityTables(string $package): array
    {
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            throw new \InvalidArgumentException(sprintf('Composer package "%s" is not installed.', $package));
        }

        $packagePath = \Composer\InstalledVersions::getInstallPath($package);
        $srcPath = $packagePath ? realpath($packagePath . '/src') : false;
        $entityPath = $srcPath ? realpath($srcPath . '/Entity') : false;

        if ($srcPath === false || $entityPath === false || !is_dir($entityPath)) {
            throw new \RuntimeException(sprintf('Package "%s" has no src/Entity directory.', $package));
        }

        $composerFile = $packagePath . '/composer.json';
        $composer = json_decode((string) file_get_contents($composerFile), true, 512, JSON_THROW_ON_ERROR);
        $prefixes = [];

        foreach ($composer['autoload']['psr-4'] ?? [] as $prefix => $directories) {
            foreach ((array) $directories as $directory) {
                if (realpath($packagePath . '/' . $directory) === $srcPath) {
                    $prefixes[] = trim($prefix, '\\') . '\\Entity\\';
                }
            }
        }

        if ($prefixes === []) {
            throw new \RuntimeException(sprintf('Package "%s" does not map src/Entity to a PSR-4 namespace.', $package));
        }

        $tables = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($entityPath, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($entityPath) + 1);
            $classSuffix = str_replace(
                [DIRECTORY_SEPARATOR, '.php'],
                ['\\', ''],
                $relativePath,
            );
            $foundClass = false;

            foreach ($prefixes as $prefix) {
                $class = $prefix . $classSuffix;

                if (!class_exists($class)) {
                    if (trait_exists($class) || interface_exists($class) || enum_exists($class)) {
                        $foundClass = true;
                        break;
                    }

                    continue;
                }

                $foundClass = true;
                $reflection = new \ReflectionClass($class);
                $tableAttributes = $reflection->getAttributes(Table::class, \ReflectionAttribute::IS_INSTANCEOF);

                if (!$reflection->isAbstract() && $tableAttributes !== []) {
                    $table = $tableAttributes[0]->newInstance()->getName();
                    $tables[$table] = $table;
                }

                break;
            }

            if (!$foundClass) {
                throw new \RuntimeException(
                    sprintf('Could not autoload an entity class for "%s".', $file->getPathname()),
                );
            }
        }

        return array_values($tables);
    }

    protected function getPackageOutputPath(?string $output, string $fileName, bool $multiplePackages): string
    {
        if ($output === null || $output === '') {
            $output = 'tmp';
        } elseif (!$multiplePackages && !is_dir($output) && !str_ends_with($output, DIRECTORY_SEPARATOR)) {
            return Path::realpath($output);
        } elseif (
            $multiplePackages
            && !is_dir($output)
            && in_array(strtolower(pathinfo($output, PATHINFO_EXTENSION)), ['yml', 'yaml'], true)
        ) {
            $extension = pathinfo($output, PATHINFO_EXTENSION);
            $base = substr($output, 0, -strlen($extension) - 1);
            $fileName = basename($base) . '-' . $fileName;
            $output = dirname($output);
        } else {
            Filesystem::mkdir($output);

            return Path::realpath($output . '/' . $fileName);
        }

        Filesystem::mkdir($output);

        return Path::realpath($output . '/' . $fileName);
    }

    protected function writeSchema(string $output, array $schema, IOInterface $io): void
    {
        $content = $this->dumpYaml($schema);
        $written = file_put_contents($output, $content);

        if ($written === false) {
            throw new \RuntimeException(sprintf('Unable to write YAML schema to "%s".', $output));
        }

        $io->writeln('[Export to] ' . $output);
    }

    /**
     * @param  array<Constraint>  $constraints
     * @param  array<Index>       $indexes
     * @param  array              $columns
     */
    protected function buildKeys(array $constraints, array $indexes, array $columns): array
    {
        $keys = [];
        $primary = [];
        $unique = [];
        $indexesByColumns = [];

        foreach ($constraints as $constraint) {
            $columnNames = $constraint->getColumnNames();

            if ($constraint->isPrimary()) {
                $primary = $columnNames;
            } elseif ($constraint->isUnique()) {
                $unique[] = $columnNames;
                $indexesByColumns[implode("\0", $columnNames)] = true;
            }
        }

        if ($primary === []) {
            $primary = array_keys(array_filter($columns, static fn($column) => $column->isPrimary()));
        }

        if ($primary !== []) {
            $keys['primary'] = count($primary) === 1 ? $primary[0] : $primary;
            $indexesByColumns[implode("\0", $primary)] = true;
        }

        $ordinaryIndexes = [];

        foreach ($indexes as $index) {
            if ($index->isPrimary ?? false) {
                continue;
            }

            $columnNames = $this->getIndexColumnNames($index);

            if ($columnNames === []) {
                continue;
            }

            $signature = implode("\0", $columnNames);

            if ($index->isUnique ?? false) {
                if (!isset($indexesByColumns[$signature])) {
                    $unique[] = $columnNames;
                    $indexesByColumns[$signature] = true;
                }

                continue;
            }

            if (!isset($indexesByColumns[$signature])) {
                $ordinaryIndexes[] = $columnNames;
                $indexesByColumns[$signature] = true;
            }
        }

        if ($ordinaryIndexes !== []) {
            $keys['index'] = $ordinaryIndexes;
        }

        if ($unique !== []) {
            $keys['unique'] = $unique;
        }

        return $keys;
    }

    protected function getDataTypeValue(Column $column): string
    {
        $type = $column->getDataType();

        if ($type === 'tinyint' && (string) ($column->getErratas()['custom_length'] ?? '') === '1') {
            return 'bool';
        }

        return $type;
    }

    /**
     * @return  list<string>
     */
    protected function getIndexColumnNames(Index $index): array
    {
        $names = [];

        foreach ($index->getColumns() as $column) {
            if ($column->getIndexExpression() !== null) {
                return [];
            }

            $name = $column->columnName;
            $subParts = $column->getErratas()['sub_parts'] ?? null;

            if ($subParts) {
                $name .= '(' . $subParts . ')';
            }

            $names[] = $name;
        }

        return $names;
    }

    protected function dumpYaml(array $schema): string
    {
        $headerLines = [
            "# yaml-language-server: \$schema=https://raw.githubusercontent.com/windwalker-io/unicorn/refs/heads/main/resources/tmpl/schema.json",
            '# Tables:',
        ];

        foreach ($schema as $tableName => $definition) {
            $tableLine = '# - ' . $tableName;
            $description = $definition['description'] ?? '';

            if ($description !== '') {
                $tableLine .= ': ' . str_replace(["\r", "\n"], ' ', $description);
            }

            $headerLines[] = $tableLine;
        }

        $header = implode("\n", $headerLines) . "\n";

        if ($schema === []) {
            return $header . "{}\n";
        }

        $lines = [];

        foreach ($schema as $tableName => $definition) {
            $lines[] = $this->quoteYaml((string) $tableName) . ':';

            if (isset($definition['description'])) {
                $lines[] = '    description: ' . $this->quoteYaml($definition['description']);
            }

            $lines[] = '    columns:';

            foreach ($definition['columns'] as $columnName => $columnDefinition) {
                $lines[] = '        ' . $this->quoteYaml((string) $columnName) . ':';

                foreach ($columnDefinition as $name => $value) {
                    $yamlValue = is_bool($value) ? ($value ? 'true' : 'false') : $this->quoteYaml((string) $value);
                    $lines[] = '            ' . $name . ': ' . $yamlValue;
                }
            }

            if (isset($definition['keys'])) {
                $lines[] = '    keys:';

                foreach ($definition['keys'] as $type => $keyDefinitions) {
                    if ($type === 'primary') {
                        $primary = (array) $keyDefinitions;
                        $lines[] = '        primary: ' . $this->dumpYamlStringList($primary, false);

                        continue;
                    }

                    $lines[] = '        ' . $type . ':';

                    foreach ($keyDefinitions as $keyColumns) {
                        $lines[] = '            - ' . $this->dumpYamlStringList($keyColumns, count($keyColumns) > 1);
                    }
                }
            }

            $lines[] = '';
        }

        return $header . implode("\n", $lines) . "\n";
    }

    protected function dumpYamlStringList(array $values, bool $asList): string
    {
        $quoted = array_map(fn($value) => $this->quoteYaml((string) $value), $values);

        if (!$asList && count($quoted) === 1) {
            return $quoted[0];
        }

        return '[' . implode(', ', $quoted) . ']';
    }

    protected function quoteYaml(string $value): string
    {
        $quoted = json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        if ($quoted === false) {
            throw new \JsonException('Unable to encode a YAML string.');
        }

        return $quoted;
    }

    public function completeOptionValues($optionName, CompletionContext $context) {}

    public function completeArgumentValues($argumentName, CompletionContext $context)
    {
        if ($argumentName === 'tables') {
            $words = $context->getWords();

            array_shift($words);
            $input = new ArgvInput($words, $this->definition);

            $tables = $input->getArgument('tables');
            $tables = array_filter($tables, fn($table) => $table !== '');
            $connection = $input->getOption('connection') ?: null;
            $db = $this->databaseManager->get($connection);
            $dbTables = array_keys($db->getSchemaManager()->getTables(refresh: true));

            return array_values(array_diff($dbTables, $tables));
        }
    }
}
