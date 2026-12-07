<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PegawaiRequest;
use App\Http\Resources\PegawaiResource;
use App\Models\PegawaiM;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PegawaiC extends Controller
{
    use ApiResponse;



    // make:fitur-api:method: Pegawai::apiPegawaiIndex
    public function apiPegawaiIndex(): \Illuminate\Http\JsonResponse
    {
        $records = \App\Models\PegawaiM::query()->get();

        return $this->successResponse('Data Pegawai berhasil diambil.', \App\Http\Resources\PegawaiResource::collection($records)->collection);
    }

    // make:fitur-api:method: Pegawai::apiPegawaiStore
    public function apiPegawaiStore(\App\Http\Requests\PegawaiRequest $request): \Illuminate\Http\JsonResponse
    {
        $record = \App\Models\PegawaiM::create($request->validated());

        return $this->successResponse('Data Pegawai berhasil dibuat.', new \App\Http\Resources\PegawaiResource($record), 201);
    }

    // make:fitur-api:method: Pegawai::apiPegawaiShow
    public function apiPegawaiShow(\App\Models\PegawaiM $idpegawai): \Illuminate\Http\JsonResponse
    {
        return $this->successResponse('Data Pegawai berhasil diambil.', new \App\Http\Resources\PegawaiResource($idpegawai));
    }

    // make:fitur-api:method: Pegawai::apiPegawaiUpdate
    public function apiPegawaiUpdate(\Illuminate\Http\Request $request, \App\Models\PegawaiM $idpegawai): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'namapegawai' => ['sometimes', 'required', 'string', 'max:255'],
        ]);
        $idpegawai->update($validated);

        return $this->successResponse('Data Pegawai berhasil diperbarui.', new \App\Http\Resources\PegawaiResource($idpegawai));
    }

    // make:fitur-api:method: Pegawai::apiPegawaiDestroy
    public function apiPegawaiDestroy(\App\Models\PegawaiM $idpegawai): \Illuminate\Http\JsonResponse
    {
        $idpegawai->delete();

        return $this->successResponse('Data Pegawai berhasil dihapus.', []);
    }
}
