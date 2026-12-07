<?php

namespace Modules\Reports\Entities;

use Illuminate\Database\Eloquent\Model;

class OperationalReportEntry extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['details' => 'array', 'event_date' => 'date', 'resolved_date' => 'date'];
}
