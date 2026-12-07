### c. Perilaku Detail Non-CRUD / Manual Method (Berdasarkan HTTP Method)
Setelah memilih Controller (baru atau existing), nama method (`camelCase`), HTTP method, dan URI/parameter, tanyakan opsi perilaku dan kelengkapan berikut:

1. **Jika HTTP Method = `GET`:**
   - Tanyakan tujuan: **Ambil 1 data (detail)** atau **Ambil banyak data (list)**.
   - Tanyakan apakah perlu **validasi input/parameter** (`confirm`).
   - Jika terkait Model: tampilkan `multiselect()` untuk memilih **kolom/atribut apa saja dari Model** yang ingin ditampilkan (gunakan `select([...])` atau pemetaan field pada response `data`).

2. **Jika HTTP Method = `POST`:**
   - Tanyakan tujuan: **Create data baru** atau **Proses / aksi khusus**.
   - Jika **Create data baru**: gunakan field/validasi yang dipilih user, simpan ke Model (`::create(...)`), dan kembalikan data hasil simpan di `data`.
   - Jika **Proses / aksi khusus**: buat kerangka validasi (jika dipilih) dan kembalikan response `successResponse` dengan payload yang relevan.

3. **Jika HTTP Method = `PUT` / `PATCH`:**
   - Tanyakan tujuan: **Update data** atau **Proses / aksi khusus**.
   - Jika **Update data**: ambil target data (berdasarkan parameter jika ada), validasi field yang dipilih, lakukan `$model->update(...)`, dan kembalikan data terbaru di `data`.

4. **Jika HTTP Method = `DELETE`:**
   - Cari data target berdasarkan parameter (jika ada), lakukan `delete()`, kembalikan `errorResponse(..., 404)` jika tidak ditemukan, atau `successResponse(null, ...)` jika berhasil dihapus.

- **Penamaan Method di Controller:** Gunakan format `camelCase` yang konsisten (contoh: `tampilPegawai`, bukan `TampilPegawai`).
