# Laravel API Generator

> Buat fondasi fitur API Laravel langsung dari terminal—mulai dari CRUD dan login hingga endpoint manual.

[![Packagist](https://img.shields.io/packagist/v/arbp/laravel-api-generator?style=flat-square)](https://packagist.org/packages/arbp/laravel-api-generator) · [Lihat repository di GitHub](https://github.com/andi2131-cloud/laravel-api-generator)

## 🚀 Mulai cepat

Pasang package Composer di project Laravel Anda:

```bash
composer require arbp/laravel-api-generator
```

Laravel akan mendaftarkan package secara otomatis. Setelah instalasi, jalankan generator:

```bash
php artisan make:fitur-api
```

## ✨ Fitur utama

| Mode | Yang dibuat |
| --- | --- |
| **CRUD** | Model, migration, Form Request, Resource, controller, dan route API |
| **Login** | Endpoint login Sanctum dengan model `User` bawaan atau model baru |
| **Manual Method** | Endpoint `GET`, `POST`, `PUT`, `PATCH`, atau `DELETE` sesuai kebutuhan |

- Interaksi terminal menggunakan Laravel Prompts.
- Bisa menambahkan method ke controller API yang sudah ada tanpa mengganti method lain.
- Response JSON memakai format konsisten: `status`, `message`, dan `data`.
- Ringkasan file dan endpoint ditampilkan setelah generator selesai.

## 📋 Persyaratan

| Komponen | Versi |
| --- | --- |
| PHP | `^8.2` (Laravel 13 memerlukan PHP `^8.3`) |
| Laravel | 11, 12, atau 13 |
| Database | SQLite atau database lain yang didukung Laravel |

## 🧭 Panduan

- [Membuat fitur CRUD](#membuat-endpoint-crud)
- [Membuat endpoint login](#membuat-endpoint-login)
- [Membuat endpoint manual](#membuat-endpoint-non-crud--manual-method)
- [Menghapus fitur](#menghapus-fitur-yang-dibuat-generator)
- [Format response](#format-response)

Jika Anda meng-clone repository untuk pengembangan package, jalankan `composer install` dari root repository. Untuk memakai generator di aplikasi, gunakan perintah `composer require` di atas.

## 🛠️ Panduan penggunaan

Command `make:fitur-api` meminta nama fitur dalam PascalCase dan pilihan login atau Non-Login. Untuk fitur Non-Login, pilih mode CRUD atau Non-CRUD; ikuti prompt interaktif sampai ringkasan file dan endpoint ditampilkan.

### Membuat endpoint CRUD

Contoh alur untuk fitur pegawai:

1. Masukkan nama fitur `Pegawai`.
2. Pilih Non-Login, lalu mode CRUD.
3. Masukkan primary key (default `id`, atau misalnya `idpegawai`).
4. Tambahkan kolom beserta tipe datanya. Untuk tipe `enum`, masukkan pilihan yang dipisahkan koma, misalnya `aktif, nonaktif`.
5. Pilih kolom yang perlu di-hash dan kolom yang wajib diisi.
6. Pilih controller baru atau controller API yang sudah ada.

`Pegawai` menghasilkan model `PegawaiM`, tabel `pegawai`, controller `PegawaiC`, Form Request, Resource, migration, dan route. Tabel serta URL tidak dijamakkan. Jika primary key yang dipilih adalah `idpegawai`, endpoint detail menggunakan `{idpegawai}`.

Route CRUD dilindungi `auth:sanctum`:

| HTTP | Endpoint contoh | Kegunaan |
| --- | --- | --- |
| `GET` | `/api/pegawai` | Mengambil daftar data |
| `POST` | `/api/pegawai` | Membuat data |
| `GET` | `/api/pegawai/{idpegawai}` | Mengambil detail data |
| `PUT` | `/api/pegawai/{idpegawai}` | Memperbarui data |
| `PATCH` | `/api/pegawai/{idpegawai}` | Memperbarui sebagian data |
| `DELETE` | `/api/pegawai/{idpegawai}` | Menghapus data |

Sesuaikan nilai primary key pada URL jika Anda menggunakan nama selain `idpegawai`. Setelah generator membuat migration fitur, terapkan migration tersebut:

```bash
php artisan migrate
```

### Membuat endpoint login

Pilih `Ya` saat ditanya apakah fitur digunakan untuk login, lalu pilih salah satu model:

- **Model bawaan `App\Models\User`**: masukkan nama fitur seperti `Auth`. Generator menggunakan tabel `users`, menambahkan dukungan token Sanctum ke model `User`, dan tidak membuat model atau migration user baru. Migration tabel `users` harus sudah dijalankan.
- **Model login baru**: generator membuat model `*M`, tabel dan migration sendiri. Tambahkan kolom `email` dan `password` saat diminta; keduanya diwajibkan untuk login dan password di-hash.

Kedua pilihan menghasilkan endpoint publik `POST /api/login`. Request berisi email dan password:

```bash
curl -X POST http://127.0.0.1:8000/api/login \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.test","password":"admin"}'
```

Jika menggunakan `User` bawaan, command opsional berikut dapat membuat akun uji lokal setelah konfirmasi:

```bash
php artisan make:admin-user
```

Command menampilkan email acak yang dibuat; password akun uji tersebut adalah `admin`. Fitur ini diblokir pada environment `production`. Jangan gunakan kredensial uji ini untuk aplikasi atau data produksi.

Response login berisi token pada `data.token`. Gunakan token tersebut sebagai Bearer token untuk mengakses endpoint yang dilindungi:

```bash
curl http://127.0.0.1:8000/api/pegawai \
  -H 'Accept: application/json' \
  -H 'Authorization: Bearer TOKEN_ANDA'
```

Generator login hanya membuat endpoint login; endpoint registrasi atau pembuatan akun untuk penggunaan nyata perlu dibuat terpisah.

### Membuat endpoint Non-CRUD / Manual Method

Untuk fitur Non-Login, pilih mode **Non-CRUD / Manual Method**, lalu isi nama method, HTTP method (`GET`, `POST`, `PUT`, `PATCH`, atau `DELETE`), dan URI tanpa awalan `/api`. Contoh URI: `laporan/{report_id}/periode/{period_id}`. Nama parameter dinormalisasi menjadi `snake_case` huruf kecil, dan jika ada beberapa parameter harus dipisahkan oleh segmen URI seperti `periode` pada contoh.

Pilih controller baru atau controller di `app/Http/Controllers/Api/` yang sudah ada. Nama method dinormalisasi menjadi `camelCase`; jika controller sudah ada, method baru ditambahkan tanpa mengganti method sebelumnya. Untuk perilakunya:

- `GET`: pilih detail atau list, apakah input perlu divalidasi, Model, dan atribut yang disertakan dalam response. List mendukung `per_page` dengan default 15 dan batas maksimal 100.
- `POST`: pilih membuat data menggunakan field Model terpilih dan validasi otomatis, atau proses/aksi khusus dengan validasi opsional.
- `PUT` / `PATCH`: pilih update data berdasarkan Model dan field terpilih, atau proses/aksi khusus dengan validasi opsional.
- `DELETE`: memilih Model; data dicari berdasarkan parameter route (atau primary key jika tidak ada parameter), lalu dihapus. Data yang tidak ditemukan menghasilkan HTTP 404.

Route manual dibuat di dalam middleware `auth:sanctum`. Model yang akan dipilih harus tersedia di `app/Models/`; untuk pilihan kolom berbasis skema, pastikan migration Model tersebut sudah dijalankan.

### Menghapus fitur yang dibuat generator

Jalankan mode penghapusan secara terpisah:

```bash
php artisan make:fitur-api --delete
```

Pilih fitur dari daftar yang terdeteksi. Route, request, resource, migration, dan controller yang dibuat khusus untuk fitur akan dibersihkan. Jika method fitur pernah disisipkan ke controller existing, hanya method yang ditandai generator yang dihapus dan controller serta method lain tetap dipertahankan. Command menanyakan apakah model `*M` dan tabel database fitur beserta seluruh datanya juga perlu dihapus; keduanya memerlukan persetujuan terpisah, dengan jawaban default `No`.

Jika tabel dipertahankan setelah file model dihapus, fitur tetap tercatat sehingga Anda dapat menjalankan `--delete` lagi untuk menghapus tabelnya. Model bawaan `App\Models\User` dan tabel `users` tidak akan dihapus oleh command ini. Pastikan tabel serta isinya memang boleh dihapus sebelum menyetujui prompt penghapusan database.

### Format response

Response sukses dan error menggunakan bentuk JSON berikut:

```json
{
  "status": true,
  "message": "Data berhasil diambil.",
  "data": []
}
```

Pada response error, `status` bernilai `false`; properti `message` dan `data` tetap tersedia. HTTP status yang sesuai juga dikirim, misalnya `401` untuk kredensial login salah dan `404` jika data tidak ditemukan.

## 📁 File yang dihasilkan

| Komponen | Lokasi / konvensi |
| --- | --- |
| Model | `app/Models/{NamaFitur}M.php` |
| Controller API | `app/Http/Controllers/Api/{NamaFitur}C.php` |
| Form Request | `app/Http/Requests/{NamaFitur}Request.php` |
| API Resource | `app/Http/Resources/{NamaFitur}Resource.php` |
| Migration | `database/migrations/` |
| Route API | `routes/api.php` |
| Trait response | `app/Traits/ApiResponse.php` |
| Template generator | `stubs/fitur-api/` |

Generator tidak menimpa file baru jika nama file target sudah digunakan dan menolak pembuatan route fitur yang sama lagi. Namun, controller existing yang Anda pilih akan diperbarui dengan method tambahan. Periksa ringkasan command setelah setiap generasi dan jalankan migration sebelum memakai tabel yang baru dibuat.

## ✅ Menjalankan test

```bash
php artisan test
```

## 📄 Lisensi

Metadata project mencantumkan lisensi MIT di `composer.json`. Sertakan file `LICENSE` pada repository sebelum distribusi agar ketentuan lisensinya jelas.
