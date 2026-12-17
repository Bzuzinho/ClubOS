<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

final class PaymentEmailEvidence extends Model
{
    use HasUuids;

    protected $table = 'payment_email_evidence';

    protected $guarded = ['id'];

    protected $hidden = ['raw_message', 'raw_sha256', 'proof', 'proof_fingerprint'];

    protected $casts = [
        'received_at' => 'datetime',
        'subject' => 'encrypted',
        'raw_message' => 'encrypted',
        'proof' => 'encrypted:array',
    ];
}
