<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The landing analyser's report for each filed flight
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stratos_landing_reports', function (Blueprint $table) {
            $table->increments('id');
            $table->string('pirep_id', 36)->unique();

            // Pulled out of the landing report so they can be queried
            $table->integer('landing_rate')->nullable();
            $table->decimal('touchdown_g', 5, 2)->nullable();
            $table->decimal('touchdown_lat', 10, 7)->nullable();
            $table->decimal('touchdown_lon', 10, 7)->nullable();
            $table->integer('landing_score')->nullable();
            $table->string('landing_grade', 4)->nullable();

            $table->json('landing_report');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stratos_landing_reports');
    }
};
