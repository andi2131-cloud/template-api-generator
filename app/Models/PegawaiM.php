<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PegawaiM extends Model
{
    protected $table = 'pegawai';

    protected $primaryKey = 'idpegawai';


    protected $fillable = ['namapegawai'];

    protected $casts = [];
}