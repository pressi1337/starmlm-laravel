<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Idempotency record for one signed link-hub call (see the migration). */
class LinkEvent extends Model
{
    protected $guarded = ['id'];
}
