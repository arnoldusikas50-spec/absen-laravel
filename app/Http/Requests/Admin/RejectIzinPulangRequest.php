<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Penolakan klaim izin pulang awal oleh admin.
 *
 * Pola FormRequest pertama di aplikasi ini: otorisasi dan validasi tidak
 * lagi tersebar di badan controller. Format respons kegagalan mengikuti
 * pola JSON aplikasi ({status,message,errors}) agar JavaScript existing
 * tidak berubah perilakunya.
 */
class RejectIzinPulangRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        // Sama dengan BaseController::isAdmin(): nama grup admin adalah
        // penentu bila diketahui; id grup 1 hanya fallback bila nama kosong.
        $roleName = strtolower(trim((string) ($user->role_name ?? '')));

        return $roleName !== '' ? $roleName === 'admin' : (int) ($user->role ?? 0) === 1;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'alasan' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, string>  $messages
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'alasan.max' => 'Alasan penolakan maksimal 500 karakter.',
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        $errors = $validator->errors();

        if ($this->ajax() || $this->expectsJson()) {
            throw new HttpResponseException(response()->json([
                'status' => false,
                'message' => $errors->first(),
                'errors' => $errors->toArray(),
                'data' => null,
            ], 422));
        }

        throw new HttpResponseException(redirect()->back()
            ->withErrors($validator)
            ->withInput());
    }
}
