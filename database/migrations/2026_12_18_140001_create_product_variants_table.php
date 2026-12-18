<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateProductVariantsTable extends Migration
{
    public function up()
    {
        if (!$this->tableExists('product_variants')) {
            Schema::create('product_variants', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('product_id');
                $table->string('variant_name');
                $table->decimal('price_override', 10, 2)->nullable();
                $table->unsignedInteger('stock_qty')->default(0);
                $table->timestamps();

                // Product ownership is checked by the API. The legacy
                // products table is not reliably FK-openable on deployment.
                $table->unique(['product_id', 'variant_name']);
                $table->index('product_id');
            });

            // On a real run the table has just been created. During --pretend,
            // CREATE TABLE is only printed, so there is nothing else to adopt.
            return;
        }

        // A previous MySQL CREATE TABLE can persist even when a later part of
        // the migration fails and Laravel does not record it. Validate and
        // adopt that table so retrying the migration is safe.
        foreach ([
            'id',
            'product_id',
            'variant_name',
            'price_override',
            'stock_qty',
            'created_at',
            'updated_at',
        ] as $column) {
            if (!$this->columnExists('product_variants', $column)) {
                throw new \RuntimeException(
                    'Existing product_variants table is missing required column: ' . $column
                );
            }
        }

        $this->ensureIndexes();
    }

    public function down()
    {
        Schema::dropIfExists('product_variants');
    }

    /**
     * Laravel 5.2 schema reads are empty under --pretend, so inspect MySQL
     * metadata directly when deciding whether to adopt the table or indexes.
     */
    private function metadata($query, array $bindings = [])
    {
        $statement = DB::connection()->getPdo()->prepare($query);
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_OBJ);
    }

    private function tableExists($table)
    {
        return count($this->metadata(
            'SELECT TABLE_NAME FROM information_schema.TABLES ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        )) > 0;
    }

    private function columnExists($table, $column)
    {
        return count($this->metadata(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        )) > 0;
    }

    private function ensureIndexes()
    {
        $indexes = $this->metadata('SHOW INDEX FROM product_variants');
        $uniqueProductVariant = false;
        $productIdIndex = false;
        $uniqueColumns = [];
        $plainColumns = [];

        foreach ($indexes as $index) {
            $index = array_change_key_case((array) $index, CASE_LOWER);
            $keyName = $index['key_name'];
            $sequence = (int) $index['seq_in_index'];

            if ((int) $index['non_unique'] === 0) {
                $uniqueColumns[$keyName][$sequence] = $index['column_name'];
            } else {
                $plainColumns[$keyName][$sequence] = $index['column_name'];
            }
        }

        foreach ($uniqueColumns as $columns) {
            ksort($columns);
            if (array_values($columns) === ['product_id', 'variant_name']) {
                $uniqueProductVariant = true;
                break;
            }
        }

        foreach ($plainColumns as $columns) {
            if (array_values($columns) === ['product_id']) {
                $productIdIndex = true;
                break;
            }
        }

        if ($uniqueProductVariant && $productIdIndex) {
            return;
        }

        Schema::table('product_variants', function (Blueprint $table) use ($uniqueProductVariant, $productIdIndex) {
            if (!$uniqueProductVariant) {
                $table->unique(
                    ['product_id', 'variant_name'],
                    'product_variants_product_variant_unique'
                );
            }
            if (!$productIdIndex) {
                $table->index('product_id', 'product_variants_product_id_index');
            }
        });
    }
}
