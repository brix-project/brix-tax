<?php

namespace Brix\Tax\Helper;

/**
 * @template T
 */
class CSVEntityTable
{
    private string $classString;
    private array $data = [];
    private array $columns = [];
    private array $keyDefinitions = [];
    private ?string $filePath;
    private array $columnOrder = [];

    /**
     * @param class-string<T> $classString
     * @param string|null $filePath
     */
    public function __construct(string $classString, ?string $filePath = null)
    {
        $this->classString = $classString;
        $this->filePath = $filePath;

        // Analysiere die Eigenschaften der Klasse, um die Spalten zu bestimmen
        $this->analyzeColumns();
        if ($filePath !== null) {
            $this->load();
        }
    }

    private function analyzeColumns(): void
    {
        $reflect = new \ReflectionClass($this->classString);
        $properties = $reflect->getProperties(\ReflectionProperty::IS_PUBLIC);

        foreach ($properties as $property) {
            $name = $property->getName();
            if (strpos($name, '_') !== 0) {
                $this->columns[] = $name;
            }
        }
    }

    public function load(?string $filePath = null): void
    {
        if ($filePath !== null) {
            $this->filePath = $filePath;
        }
        if (!file_exists($this->filePath)) {
            return;
        }

        $handle = fopen($this->filePath, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Konnte die Datei nicht öffnen: {$this->filePath}");
        }

        // Lese die erste Zeile als Header, um die Spaltenreihenfolge zu bestimmen
        $header = fgetcsv($handle, escape: "\\");
        if ($header === false) {
            fclose($handle);
            return;
        }

        $this->columnOrder = $header;

        while (($row = fgetcsv($handle, escape: "\\")) !== false) {

            if (count($row) === 1 && $row[0] === null) {
                continue; // Skip empty rows
            }
            $object = (new \ReflectionClass($this->classString))->newInstanceWithoutConstructor();
            foreach ($header as $index => $column) {
                $value = $row[$index] ?? null;
                if (in_array($column, $this->columns)) {
                    $property = $column;
                    $value = $this->deserializeValue($object, $property, $value);
                    $object->$property = $value;
                }
            }
            
            // Setze fehlende Spalten auf null
            foreach ($this->columns as $column) {
                if (!in_array($column, $header)) {
                    $object->$column = (new \ReflectionClass($this->classString))->getDefaultProperties()[$column] ?? null;
                }
            }
            
            $this->data[] = $object;
        }

        fclose($handle);
    }

    private function deserializeValue($object, string $property, $value)
    {
        $reflect = new \ReflectionProperty($object, $property);
        $type = $reflect->getType();

        if ($type instanceof \ReflectionNamedType) {
            $typeName = $type->getName();

            if ($typeName === 'array') {
                // Annahme: Es handelt sich um ein String-Array, serialisiert als JSON
                return json_decode($value, true) ?? [];
            } elseif ($typeName === 'bool') {
                return strtolower($value) === 'y';
            } elseif ($typeName === 'int') {
                return (int)$value;
            } elseif ($typeName === 'float') {
                return (float)$value;
            } else {
                return $value;
            }
        }

        return $value;
    }

    private function serializeValue($value)
    {
        if (is_array($value)) {
            // Serialisiere Arrays als JSON
            return json_encode($value);
        } elseif (is_bool($value)) {
            // Boolesche Werte als 'y' oder 'n'
            return $value ? 'y' : 'n';
        } else {
            return $value;
        }
    }

    public function save(): void
    {
        if ($this->filePath === null) {
            throw new \LogicException('Cannot save CSV table without a file path');
        }
        $header = $this->columnOrder ?: $this->columns;
        foreach ($this->columns as $column) {
            if (!in_array($column, $header, true)) {
                $header[] = $column;
            }
        }
        $rows = (function () use ($header): \Generator {
            foreach ($this->data as $object) {
                $row = [];
                foreach ($header as $column) {
                    $row[] = property_exists($object, $column)
                        ? $this->serializeValue($object->$column) : null;
                }
                yield $row;
            }
        })();
        self::writeRowsAtomic($this->filePath, $header, $rows);
        echo "writing $this->filePath\n";
    }

    /**
     * Schreibt eine vollständige CSV und ersetzt das Original erst bei Erfolg.
     * Raw CSV rows erlauben auch einen Upgrade-Cleanup ohne Verlust fremder Spalten.
     *
     * @param list<string> $header
     * @param iterable<array> $rows
     * @example CSVEntityTable::writeRowsAtomic($path, ['id'], [['A']]);
     * @see self::save()
     * @throws \RuntimeException Bei Schreib-, Flush- oder Rename-Fehlern.
     */
    public static function writeRowsAtomic(string $path, array $header, iterable $rows): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            throw new \RuntimeException("CSV directory does not exist: $directory");
        }
        // Temporäre Datei im selben Verzeichnis: Rename bleibt atomar.
        $tempPath = tempnam($directory, '.csv-');
        if ($tempPath === false) {
            throw new \RuntimeException("Cannot create temporary CSV for $path");
        }
        $handle = null;
        try {
            if (realpath(dirname($tempPath)) !== realpath($directory)) {
                throw new \RuntimeException("Temporary CSV is not on the target filesystem: $path");
            }
            $handle = fopen($tempPath, 'w');
            if ($handle === false) {
                throw new \RuntimeException("Cannot open temporary CSV for $path");
            }
            if (fputcsv($handle, $header, escape: "\\") === false) {
                throw new \RuntimeException("Cannot write CSV header for $path");
            }
            foreach ($rows as $row) {
                if (fputcsv($handle, $row, escape: "\\") === false) {
                    throw new \RuntimeException("Cannot write CSV row for $path");
                }
            }
            if (!fflush($handle) || !fsync($handle)) {
                throw new \RuntimeException("Cannot flush CSV for $path");
            }
            fclose($handle);
            $handle = null;
            if (is_file($path)) {
                $permissions = fileperms($path);
                if ($permissions === false || !chmod($tempPath, $permissions & 0777)) {
                    throw new \RuntimeException("Cannot preserve CSV permissions for $path");
                }
            }
            if (!rename($tempPath, $path)) {
                throw new \RuntimeException("Cannot replace CSV $path");
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * @param array $conditions
     * @return array<T>
     */
    public function query(array $conditions): array
    {
        $results = [];

        foreach ($this->data as $object) {
            $match = true;
            foreach ($conditions as $property => $value) {

                if (!property_exists($object, $property)) {
                    $match = false;
                    break;
                }
                $propertyValue = $object->$property;

                // Allow comparison of floats
                if (is_float($propertyValue) || is_float($value)) {
                    $propertyValue = number_format($propertyValue, 2, '.', '');
                    $value = number_format($value, 2, '.', '');
                }

                if ($propertyValue != $value) {
                    $match = false;
                    break;
                }

            }
            if ($match) {
                $results[] = $object;
            }
        }

        return $results;
    }


    /**
     * @param array $condition
     * @return T|null
     */
    public function select(array $condition) : ?object
    {
        $results = $this->query($condition);
        if (count($results) === 0) {
            return null;
        }
        return $results[0];
    }

    public function sort(string $column, string $order = 'ASC'): void
    {
        usort($this->data, function ($a, $b) use ($column, $order) {
            if (!property_exists($a, $column) || !property_exists($b, $column)) {
                return 0;
            }

            if ($a->$column == $b->$column) {
                return 0;
            }

            if ($order === 'ASC') {
                return ($a->$column < $b->$column) ? -1 : 1;
            } else {
                return ($a->$column > $b->$column) ? -1 : 1;
            }
        });
    }

    public function addKeyDefinition(array $columns): void
    {
        $this->keyDefinitions[] = $columns;
    }
    
    /**
     * @return \Generator<T>|T[]
     */
    public function getGenerator(): \Generator
    {
        foreach ($this->data as $object) {
            yield $object;
        }
    }
    

    private function validateUniqueConstraints($object, &$constaintColumns, &$constraintValues): bool
    {
        foreach ($this->keyDefinitions as $keyColumns) {
            foreach ($this->data as $existingObject) {
                $isDuplicate = true;
                foreach ($keyColumns as $column) {
                    if ($object->$column != $existingObject->$column) {
                        $isDuplicate = false;
                        break;
                    }
                }
                if ($isDuplicate) {
                    $constaintColumns = $keyColumns;
                    $constraintValues = array_map(function($column) use ($object) {
                        return $object->$column;
                    }, $keyColumns);
                    return false;
                }
            }
        }
        return true;
    }

    public function addObject($object): void
    {
        if (!$this->validateUniqueConstraints($object, $columns, $values)) {
            throw new \Exception("Unique Constraint violated for columns " . implode(", ", $columns) . " with values " . implode(", ", $values));
        }
        $this->data[] = $object;
    }

    public function removeObject($object): void
    {
        foreach ($this->data as $index => $existingObject) {
            if ($existingObject === $object) {
                unset($this->data[$index]);
                $this->data = array_values($this->data);
                return;
            }
        }
    }

    /**
     * @return array<T>
     */
    public function getData(): array
    {
        return $this->data;
    }
}
