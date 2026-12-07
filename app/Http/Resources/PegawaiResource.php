<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PegawaiResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'idpegawai' => $this->idpegawai,
            'namapegawai' => $this->namapegawai,
        ];
    }
}