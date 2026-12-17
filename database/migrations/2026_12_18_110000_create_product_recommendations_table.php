<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateProductRecommendationsTable extends Migration
{
    public function up()
    {
        if (!$this->tableExists('product_recommendations')) {
            Schema::create('product_recommendations', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('product_id');
                $table->unsignedInteger('recommended_product_id');
                $table->timestamps();
            });
        }

        // MySQL DDL is not rolled back when a migration fails. If an earlier
        // attempt created the table but did not reach Laravel's migrations
        // table, adopt that table after verifying its shape, then finish any
        // missing indexes and foreign keys before Laravel records the migration.
        foreach ([
            'id',
            'product_id',
            'recommended_product_id',
            'created_at',
            'updated_at',
        ] as $column) {
            if (!$this->columnExists('product_recommendations', $column)) {
                throw new \RuntimeException(
                    'Existing product_recommendations table is missing required column: ' . $column
                );
            }
        }

        $this->ensureUniqueProductPair();
        $this->ensureProductForeignKey(
            'product_id',
            'product_recommendations_product_fk'
        );
        $this->ensureProductForeignKey(
            'recommended_product_id',
            'product_recommendations_recommended_fk'
        );
    }

    /**
     * Run read-only metadata queries through PDO directly. Laravel 5.2's
     * migrate --pretend returns an empty result for every SELECT, which makes
     * Schema::hasTable/hasColumn report false for real existing tables.
     */
    private function metadata($query, array $bindings = [])
    {
        $statement = DB::connection()->getPdo()->prepare($query);
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_OBJ);
    }

    private function tableExists($table)
    {
        $rows = $this->metadata(
            'SELECT TABLE_NAME FROM information_schema.TABLES ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        return count($rows) > 0;
    }

    private function columnExists($table, $column)
    {
        $rows = $this->metadata(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );

        return count($rows) > 0;
    }

    public function down()
    {
        Schema::dropIfExists('product_recommendations');
    }

    private function ensureUniqueProductPair()
    {
        $indexes = $this->metadata('SHOW INDEX FROM product_recommendations');
        $uniqueIndexes = [];

        foreach ($indexes as $index) {
            // PDO/MySQL can return result property names in lowercase even
            // when SHOW INDEX uses mixed-case column labels.
            $index = array_change_key_case((array) $index, CASE_LOWER);

            if ((int) $index['non_unique'] !== 0) {
                continue;
            }

            $uniqueIndexes[$index['key_name']][(int) $index['seq_in_index']] = $index['column_name'];
        }

        foreach ($uniqueIndexes as $columns) {
            ksort($columns);
            if (array_values($columns) === ['product_id', 'recommended_product_id']) {
                return;
            }
        }

        Schema::table('product_recommendations', function (Blueprint $table) {
            $table->unique(
                ['product_id', 'recommended_product_id'],
                'product_recommendations_product_pair_unique'
            );
        });
    }

    private function ensureProductForeignKey($column, $constraintName)
    {
        $foreignKeys = $this->metadata(
            'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME ' .
            'FROM information_schema.KEY_COLUMN_USAGE ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ' .
            'AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            ['product_recommendations', $column]
        );

        foreach ($foreignKeys as $foreignKey) {
            // Use normalized keys since PDO driver versions differ in how
            // they preserve the casing of information_schema result labels.
            $foreignKey = array_change_key_case((array) $foreignKey, CASE_LOWER);

            if ($foreignKey['referenced_table_name'] === 'products' &&
                $foreignKey['referenced_column_name'] === 'id') {
                return;
            }

            throw new \RuntimeException(
                'Existing product_recommendations foreign key does not match products.id for ' . $column
            );
        }

        Schema::table('product_recommendations', function (Blueprint $table) use ($column, $constraintName) {
            $table->foreign($column, $constraintName)
                ->references('id')->on('products')->onDelete('cascade');
        });
    }
}
