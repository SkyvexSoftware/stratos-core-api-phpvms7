<?php

namespace Modules\StratosCore\Models;

use App\Contracts\Model;
use App\Models\Pirep;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The landing analyser's report Stratos filed with a PIREP, with the touchdown
 * figures pulled out so they can be queried
 *
 * @property int $id
 * @property string $pirep_id
 * @property ?int $landing_rate
 * @property ?float $touchdown_g
 * @property ?float $touchdown_lat
 * @property ?float $touchdown_lon
 * @property ?int $landing_score
 * @property ?string $landing_grade
 * @property array $landing_report
 * @property Pirep $pirep
 */
class LandingReport extends Model
{
    public $table = 'stratos_landing_reports';

    protected $fillable = [
        'pirep_id',
        'landing_rate',
        'touchdown_g',
        'touchdown_lat',
        'touchdown_lon',
        'landing_score',
        'landing_grade',
        'landing_report',
    ];

    protected $casts = [
        'landing_rate' => 'integer',
        'touchdown_g' => 'float',
        'touchdown_lat' => 'float',
        'touchdown_lon' => 'float',
        'landing_score' => 'integer',
        'landing_report' => 'array',
    ];

    public function pirep(): BelongsTo
    {
        return $this->belongsTo(Pirep::class, 'pirep_id');
    }
}
