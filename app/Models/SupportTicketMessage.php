<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportTicketMessage extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['support_ticket_id', 'author_type', 'author_id', 'author_name', 'body'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function ticket()
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }
}
