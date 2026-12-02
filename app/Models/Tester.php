<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An email allowed to try the app in test mode while VFD is off.
 *
 * @property int $id
 * @property string $email
 * @property string|null $note
 * @property int|null $added_by
 */
class Tester extends Model
{
    protected $fillable = ['email', 'note', 'added_by'];
}
