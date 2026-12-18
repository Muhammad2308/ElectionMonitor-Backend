<?php

namespace App\Modules\Incidents\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null
            && $this->user()->status === 'active'
            && $this->user()->can('incidents.create');
    }

    public function rules(): array
    {
        $mimeRules = match ($this->input('type')) {
            'image' => ['mimetypes:image/jpeg,image/png,image/webp'],
            'audio' => ['mimetypes:audio/mpeg,audio/aac,audio/ogg,application/ogg,audio/opus,audio/mp4,audio/x-m4a,video/mp4,audio/wav,audio/x-wav,audio/webm,video/webm'],
            'video' => ['mimetypes:video/mp4,video/quicktime,video/webm'],
            default => [],
        };
        return [
            'incident_id' => ['required', 'uuid', 'exists:incidents,id'],
            'file'        => [
                'required',
                'file',
                'max:20480', // 20 MB
                'mimes:jpeg,jpg,png,webp,mp4,mov,webm,mp3,aac,ogg,oga,opus,m4a,wav',
                ...$mimeRules,
            ],
            'type'        => ['required', 'in:image,audio,video'],
        ];
    }
}
