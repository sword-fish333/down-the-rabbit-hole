<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** A new profile picture. Raster formats only — `image` already refuses SVG. */
class UpdateAvatarRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'profile_img' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048',
        ];
    }
}
