<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Accelerator extends Model
{
    protected $fillable = ['key', 'name', 'category'];

    public function runs(): HasMany
    {
        return $this->hasMany(AcceleratorRun::class);
    }
}
