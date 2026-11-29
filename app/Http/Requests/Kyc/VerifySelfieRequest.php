<?php

namespace App\Http\Requests\Kyc;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class VerifySelfieRequest extends FormRequest
{
    private const MAX_BYTES = 3_000_000;      // decoded image
    private const MIN_SHORT_SIDE = 480;       // VFD recommends 600x800 to 960x1280
    private const ALLOWED = ['image/jpeg', 'image/png', 'image/bmp', 'image/x-ms-bmp'];

    private ?string $cleanBase64 = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'selfie' => ['required', 'string', 'max:4200000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            // Accept "data:image/jpeg;base64,..." as well as raw base64.
            $raw = (string) $this->input('selfie');
            $raw = preg_replace('/^data:image\/[a-z\-]+;base64,/i', '', $raw);
            $raw = preg_replace('/\s+/', '', $raw);

            $bytes = base64_decode($raw, true);

            if ($bytes === false || $bytes === '') {
                $v->errors()->add('selfie', 'The selfie could not be read. Please retake it.');
                return;
            }

            if (strlen($bytes) > self::MAX_BYTES) {
                $v->errors()->add('selfie', 'The selfie is too large. Please retake it.');
                return;
            }

            $info = @getimagesizefromstring($bytes);

            if ($info === false || !in_array($info['mime'] ?? '', self::ALLOWED, true)) {
                $v->errors()->add('selfie', 'The selfie must be a JPEG or PNG photo.');
                return;
            }

            if (min($info[0], $info[1]) < self::MIN_SHORT_SIDE) {
                $v->errors()->add('selfie', 'The selfie is too small. Please retake it closer to the camera.');
                return;
            }

            $this->cleanBase64 = $raw;
        });
    }

    /** The validated image as plain base64 (no data: prefix). */
    public function imageBase64(): string
    {
        return (string) $this->cleanBase64;
    }
}