<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateProductRecommendationsTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('product_recommendations')) {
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
            if (!Schema::hasColumn('product_recommendations', $column)) {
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

    public function down()
    {
        Schema::dropIfExists('product_recommendations');
    }

    private function ensureUniqueProductPair()
    {
        $indexes = DB::select('SHOW INDEX FROM product_recommendations');
        $uniqueIndexes = [];

        foreach ($indexes as $index) {
            if ((int) $index->Non_unique !== 0) {
                continue;
            }

            $uniqueIndexes[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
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
        $foreignKeys = DB::select(
            'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME ' .
            'FROM information_schema.KEY_COLUMN_USAGE ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ' .
            'AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            ['product_recommendations', $column]
        );

        foreach ($foreignKeys as $foreignKey) {
            if ($foreignKey->REFERENCED_TABLE_NAME === 'products' &&
                $foreignKey->REFERENCED_COLUMN_NAME === 'id') {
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
