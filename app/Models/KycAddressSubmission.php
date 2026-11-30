<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tier 3 address + proof, reviewed by compliance.
 *
 * @property int $id
 * @property int $user_id
 * @property string $address_line
 * @property string $city
 * @property string $state
 * @property string $document_type
 * @property \Illuminate\Support\Carbon $document_date
 * @property string $document_disk
 * @property string $document_path
 * @property string $document_mime
 * @property int $document_size
 * @property string $status
 * @property int|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property string|null $rejection_reason
 * @property string|null $review_notes
 * @property string|null $vfd_upgrade_error
 * @property \Illuminate\Support\Carbon|null $vfd_upgraded_at
 */
class KycAddressSubmission extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public const DOCUMENT_TYPES = [
        'utility_bill' => 'Utility bill',
        'bank_statement' => 'Bank statement',
        'tenancy_agreement' => 'Tenancy agreement',
        'government_letter' => 'Government-issued letter',
    ];

    protected $fillable = [
        'user_id', 'address_line', 'city', 'state',
        'document_type', 'document_date', 'document_disk', 'document_path', 'document_mime', 'document_size',
        'status', 'reviewed_by', 'reviewed_at', 'rejection_reason', 'review_notes',
        'vfd_upgrade_error', 'vfd_upgraded_at', 'ip_address',
    ];

    /** Where the file is stored is never sent to a browser or the app. */
    protected $hidden = ['document_disk', 'document_path'];

    protected $appends = ['document_type_label'];

    protected function casts(): array
    {
        return [
            'document_date' => 'date:Y-m-d',
            'document_size' => 'integer',
            'reviewed_at' => 'datetime',
            'vfd_upgraded_at' => 'datetime',
        ];
    }

    public function getDocumentTypeLabelAttribute(): string
    {
        return self::DOCUMENT_TYPES[$this->document_type] ?? $this->document_type;
    }

    public function fullAddress(): string
    {
        return implode(', ', array_filter([trim($this->address_line), trim($this->city), trim($this->state)]));
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }
}
