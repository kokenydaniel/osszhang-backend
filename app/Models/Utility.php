<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Utility extends Model {
    protected $fillable = ['household_id', 'type', 'total', 'due_date', 'paid_date', 'paid_by', 'split_rule', 'encrypted_payload', 'utility_service_id', 'meter_id', 'utility_document_extraction_id'];
    protected $casts = ['total' => 'float'];
}
