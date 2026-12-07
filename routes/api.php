<?php

use App\Http\Controllers\Api\AuthentikasiC;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PegawaiC;
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// make:fitur-api: Authentikasi
Route::post('login', [AuthentikasiC::class, 'login']);

// make:fitur-api: Pegawai
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('pegawai', [PegawaiC::class, 'apiPegawaiIndex']);
    Route::post('pegawai', [PegawaiC::class, 'apiPegawaiStore']);
    Route::get('pegawai/{idpegawai}', [PegawaiC::class, 'apiPegawaiShow']);
    Route::put('pegawai/{idpegawai}', [PegawaiC::class, 'apiPegawaiUpdate']);
    Route::patch('pegawai/{idpegawai}', [PegawaiC::class, 'apiPegawaiUpdate']);
    Route::delete('pegawai/{idpegawai}', [PegawaiC::class, 'apiPegawaiDestroy']);
});
