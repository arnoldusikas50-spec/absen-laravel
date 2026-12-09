{{--
    Skrip submit form modul OSIS mengikuti pola proyek (users, poin-siswa):
    controller OsisController selalu menjawab JSON, jadi form dikirim via
    fetch + SweetAlert, bukan submit biasa yang menampilkan JSON mentah.

    - form[data-osis-ajax]              : simpan/ubah (sukses -> reload, atau
                                          redirect ke data-redirect bila diisi)
    - form[data-osis-delete][data-nama] : konfirmasi hapus via Swal lalu fetch
--}}
<script>
document.addEventListener('DOMContentLoaded', () => {
    const kirimForm = async (form) => {
        const response = await fetch(form.action || window.location.href, {
            method: (form.method || 'POST').toUpperCase(),
            body: new FormData(form),
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        let result = null;

        try {
            result = await response.json();
        } catch (error) {
            result = null;
        }

        return { response, result };
    };

    const tampilkanSukses = async (result) => {
        await Swal.fire({
            icon: 'success',
            title: 'Berhasil',
            text: (result && result.message) || 'Tersimpan.',
            timer: 1500,
            showConfirmButton: false,
        });
    };

    const tampilkanGagal = (result) => {
        Swal.fire({
            icon: 'error',
            title: 'Gagal',
            text: (result && result.message) || 'Gagal menyimpan — periksa isian lalu coba lagi.',
        });
    };

    document.querySelectorAll('form[data-osis-ajax]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (typeof Swal === 'undefined') {
                form.submit();
                return;
            }

            const tombol = form.querySelector('[type="submit"]');
            const labelAsli = tombol ? tombol.innerHTML : '';

            if (tombol) {
                tombol.disabled = true;
                tombol.innerHTML = '<span class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white/70 border-t-transparent"></span> Menyimpan...';
            }

            try {
                const { response, result } = await kirimForm(form);

                if (response.ok && result && result.status) {
                    await tampilkanSukses(result);

                    if (form.dataset.redirect) {
                        window.location.href = form.dataset.redirect;
                    } else {
                        window.location.reload();
                    }
                    return;
                }

                tampilkanGagal(result);
            } catch (error) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'Terjadi kesalahan pada server. Silakan coba lagi.',
                });
            } finally {
                if (tombol) {
                    tombol.disabled = false;
                    tombol.innerHTML = labelAsli;
                }
            }
        });
    });

    document.querySelectorAll('form[data-osis-delete]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (typeof Swal === 'undefined') {
                form.submit();
                return;
            }

            const nama = form.dataset.nama || 'data ini';
            const konfirmasi = await Swal.fire({
                title: 'Hapus data?',
                text: '"' + nama + '" akan dihapus permanen.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Hapus',
                cancelButtonText: 'Batal',
                reverseButtons: true,
            });

            if (! konfirmasi.isConfirmed) {
                return;
            }

            const tombol = form.querySelector('[type="submit"]');

            if (tombol) {
                tombol.disabled = true;
            }

            try {
                const { response, result } = await kirimForm(form);

                if (response.ok && result && result.status) {
                    await tampilkanSukses(result);
                    window.location.reload();
                    return;
                }

                tampilkanGagal(result);
            } catch (error) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'Terjadi kesalahan pada server. Silakan coba lagi.',
                });
            } finally {
                if (tombol) {
                    tombol.disabled = false;
                }
            }
        });
    });
});
</script>
