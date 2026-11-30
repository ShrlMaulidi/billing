import { useState } from 'react';
import { AlertTriangle, CheckCircle, Download, Info, Upload, XCircle } from 'react-feather';
import { Button, Input, Label, Modal, ModalBody, ModalFooter, ModalHeader, Progress, Spinner } from 'reactstrap';
import DataTable from './DataTable';
import { FileUpload } from './ui';
import { angka, rupiah } from '../lib/format';
import { api } from '../lib/ui';

/** Daftar baris bermasalah sebagai CSV (pemisah titik koma agar langsung rapi di Excel berbahasa Indonesia). */
const unduhGagal = (baris) => {
    // Awalan = + - @ diberi petik agar tidak dijalankan sebagai rumus saat dibuka di Excel
    const sel = (v) => `"${String(v ?? '').replace(/^[=+\-@]/, "'$&").replaceAll('"', '""')}"`;
    const isi = [['Baris', 'Nama', 'Masalah'], ...baris.map((b) => [b.baris, b.nama, b.galat.join('; ')])].map((r) => r.map(sel).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob(['﻿', isi], { type: 'text/csv;charset=utf-8' }));
    const a = Object.assign(document.createElement('a'), { href: url, download: 'import-pelanggan-bermasalah.csv' });
    a.click();
    URL.revokeObjectURL(url);
};

const tunggu = (ms) => new Promise((r) => setTimeout(r, ms));

const KOLOM_PRATINJAU = [
    { key: 'nama', label: 'Nama', kartu: 'judul', render: (r) => <>{r.nama || <span className="f-light">(kosong)</span>}<br /><small className="f-light">Baris {r.baris}{r.tlp ? ` · ${r.tlp}` : ''}</small></> },
    { key: 'cabang', label: 'Cabang', render: (r) => r.cabang ?? '-' },
    { key: 'paket', label: 'Paket', render: (r) => (r.paket ? <>{r.paket}<br /><small className="f-light">{r.koneksi}{r.akun ? ` · ${r.akun}` : ''}</small></> : '-') },
    {
        key: 'tagihan', label: 'Tagihan Muncul', sortValue: (r) => r.tagihan?.jumlah ?? -1,
        render: (r) => (r.tagihan ? (r.tagihan.jumlah ? <span className={r.tagihan.jumlah > 1 ? 'text-warning fw-semibold' : ''}>{r.tagihan.jumlah} bulan · {rupiah(r.tagihan.total)}</span> : <span className="text-success">Tidak ada</span>) : '-'),
    },
    {
        key: 'status', label: 'Status', kartu: 'penuh', sortValue: (r) => (r.galat.length ? 0 : 1),
        render: (r) => (r.galat.length
            ? <ul className="import-galat">{r.galat.map((g) => <li key={g}>{g}</li>)}</ul>
            : <span className="badge badge-light-success">Siap</span>),
    },
];

/**
 * Import Excel Data Pelanggan: download template → unggah .xlsx → pratinjau (dicek server, belum disimpan) → simpan
 * bertahap dengan progress. Router MikroTik tidak diubah. onSelesai dipanggil setelah ada pelanggan yang tersimpan.
 */
export default function ImportPelanggan({ isOpen, toggle, onSelesai }) {
    const [tahap, setTahap] = useState('pilih'); // pilih | periksa | pratinjau | simpan | selesai
    const [file, setFile] = useState(null);
    const [galat, setGalat] = useState('');
    const [pratinjau, setPratinjau] = useState(null);
    const [proses, setProses] = useState(null);
    const [bermasalahSaja, setBermasalahSaja] = useState(false);
    const menyimpan = tahap === 'simpan';

    const tutup = () => {
        if (menyimpan) return;
        toggle();
        setTahap('pilih');
        setFile(null);
        setGalat('');
        setPratinjau(null);
        setProses(null);
        setBermasalahSaja(false);
    };

    const periksa = async () => {
        setTahap('periksa');
        setGalat('');
        const data = new FormData();
        data.append('file', file);
        try {
            const res = await api('POST', '/pelanggan/import/pratinjau', data);
            setPratinjau(res);
            setBermasalahSaja(res.siap < res.total);
            setTahap('pratinjau');
        } catch (err) {
            setGalat(err.errors?.file?.[0] ?? err.message);
            setTahap('pilih');
        }
    };

    // Simpan per beberapa baris sampai selesai; bila terputus, tombol Lanjutkan meneruskan dari baris terakhir di server
    const simpan = async () => {
        setTahap('simpan');
        setGalat('');
        let terakhir = proses;
        try {
            for (;;) {
                try {
                    terakhir = await api('POST', '/pelanggan/import/simpan', { token: pratinjau.token });
                } catch (err) {
                    if (err.status !== 409) throw err;
                    await tunggu(1500);
                    continue;
                }
                setProses(terakhir);
                if (terakhir.selesai) break;
            }
            setTahap('selesai');
            onSelesai?.();
        } catch (err) {
            // Sesi kedaluwarsa: tidak bisa dilanjutkan, tampilkan yang sempat tersimpan
            setGalat(err.errors?.token?.[0] ?? `${err.message}. Tekan Lanjutkan Import untuk meneruskan.`);
            setTahap(err.errors?.token && terakhir ? 'selesai' : 'pratinjau');
            if (terakhir?.berhasil) onSelesai?.();
        }
    };

    const bermasalah = pratinjau?.baris.filter((b) => b.galat.length) ?? [];
    const banyakTagihan = pratinjau?.baris.filter((b) => !b.galat.length && b.tagihan?.jumlah > 1).length ?? 0;

    return (
        <Modal isOpen={isOpen} toggle={tutup} size="xl" centered scrollable backdrop={menyimpan ? 'static' : true} keyboard={!menyimpan}>
            <ModalHeader toggle={menyimpan ? undefined : tutup}>Import Pelanggan dari Excel</ModalHeader>
            <ModalBody>
                {galat && (
                    <div className="alert alert-light-danger d-flex gap-2 align-items-start">
                        <XCircle size={16} className="flex-shrink-0 mt-1" /><span>{galat}</span>
                    </div>
                )}

                {(tahap === 'pilih' || tahap === 'periksa') && (
                    <div className="import-langkah">
                        <ol className="mb-3 ps-3">
                            <li>Download template, lalu isi data pelanggan di sheet <strong>Data Pelanggan</strong> (kolom bertanda * wajib). Daftar cabang, router, dan paket ada di sheet <strong>Pilihan</strong>.</li>
                            <li>Isi <strong>Lunas Sampai Tagihan</strong> dengan bulan tagihan terakhir yang sudah dibayar di sistem lama, agar tidak muncul sebagai tunggakan.</li>
                            <li>Unggah file. Data diperiksa dulu dan <strong>belum disimpan</strong> sampai Anda menekan Import.</li>
                        </ol>
                        <a href="/pelanggan/import/template" className="btn btn-outline-primary mb-3"><Download size={14} className="me-1" />Download Template</a>
                        <FileUpload value={file} onChange={(f) => { setFile(f); setGalat(''); }} accept=".xlsx" hint="File Excel .xlsx, maks 5 MB dan 2.000 pelanggan" />
                        <div className="alert alert-light-info d-flex gap-2 align-items-start mt-3 mb-0 small">
                            <Info size={16} className="flex-shrink-0 mt-1" />
                            <span>Router MikroTik <strong>tidak diubah</strong>: pastikan akun PPPoE/Hotspot/IP pelanggan sudah ada di router. Akun login pelanggan dibuat otomatis (username & password awal = No HP).</span>
                        </div>
                    </div>
                )}

                {tahap === 'pratinjau' && pratinjau && (
                    <>
                        <div className="import-ringkas mb-3">
                            <span className="badge badge-light-success"><CheckCircle size={13} className="me-1" />{angka(pratinjau.siap)} siap diimport</span>
                            {bermasalah.length > 0 && <span className="badge badge-light-danger"><XCircle size={13} className="me-1" />{angka(bermasalah.length)} bermasalah (tidak diimport)</span>}
                            <span className="f-light small">dari {angka(pratinjau.total)} baris di {file?.name}</span>
                        </div>
                        {banyakTagihan > 0 && (
                            <div className="alert alert-light-warning d-flex gap-2 align-items-start small">
                                <AlertTriangle size={16} className="flex-shrink-0 mt-1" />
                                <span>{angka(banyakTagihan)} pelanggan akan langsung punya <strong>lebih dari 1 tagihan belum dibayar</strong>. Bila sebenarnya sudah lunas di sistem lama, isi kolom Lunas Sampai Tagihan lalu unggah ulang.</span>
                            </div>
                        )}
                        {pratinjau.diabaikan.length > 0 && <p className="small f-light">Kolom tidak dikenal dan diabaikan: {pratinjau.diabaikan.join(', ')}</p>}
                        <div className="d-flex flex-wrap gap-2 align-items-center justify-content-between mb-2">
                            {bermasalah.length > 0 ? (
                                <div className="form-check form-switch mb-0">
                                    <Input type="switch" id="import-bermasalah" checked={bermasalahSaja} onChange={(e) => setBermasalahSaja(e.target.checked)} />
                                    <Label for="import-bermasalah" check>Tampilkan yang bermasalah saja</Label>
                                </div>
                            ) : <span />}
                            {bermasalah.length > 0 && <Button size="sm" color="light" onClick={() => unduhGagal(bermasalah)}><Download size={13} className="me-1" />Unduh daftar bermasalah</Button>}
                        </div>
                        <DataTable data={bermasalahSaja ? bermasalah : pratinjau.baris} columns={KOLOM_PRATINJAU} rowKey="baris" exportable={false} emptyText="Tidak ada baris" />
                    </>
                )}

                {(tahap === 'simpan' || tahap === 'selesai') && (
                    <div className="import-proses">
                        {tahap === 'simpan' && (
                            <>
                                <p className="mb-2"><Spinner size="sm" className="me-2" />Menyimpan pelanggan… jangan tutup halaman ini.</p>
                                <Progress value={proses ? (proses.diproses / proses.total) * 100 : 0} className="mb-2" />
                                <p className="small f-light mb-0">{angka(proses?.diproses ?? 0)} dari {angka(proses?.total ?? pratinjau.siap)} baris diproses</p>
                            </>
                        )}
                        {tahap === 'selesai' && proses && (
                            <>
                                <div className="d-flex gap-2 align-items-center mb-3">
                                    <CheckCircle size={22} className="text-success flex-shrink-0" />
                                    <strong>{angka(proses.berhasil)} pelanggan berhasil ditambahkan{proses.gagal.length > 0 && `, ${angka(proses.gagal.length)} gagal`}.</strong>
                                </div>
                                {proses.gagal.length > 0 && (
                                    <>
                                        <p className="small mb-2">Baris berikut berubah sejak diperiksa sehingga tidak disimpan:</p>
                                        <ul className="import-galat mb-3">{proses.gagal.map((g) => <li key={g.baris}>Baris {g.baris} · {g.nama}: {g.galat.join('; ')}</li>)}</ul>
                                        <Button size="sm" color="light" onClick={() => unduhGagal(proses.gagal)}><Download size={13} className="me-1" />Unduh daftar gagal</Button>
                                    </>
                                )}
                            </>
                        )}
                    </div>
                )}
            </ModalBody>
            <ModalFooter>
                {tahap === 'pratinjau' && <Button color="light" className="me-auto" onClick={() => { setTahap('pilih'); setFile(null); setPratinjau(null); setGalat(''); }}>Pilih File Lain</Button>}
                {!menyimpan && <Button color="light" onClick={tutup}>{tahap === 'selesai' ? 'Tutup' : 'Batal'}</Button>}
                {(tahap === 'pilih' || tahap === 'periksa') && (
                    <Button color="primary" disabled={!file || tahap === 'periksa'} onClick={periksa}>
                        {tahap === 'periksa' ? <><Spinner size="sm" className="me-1" />Memeriksa…</> : <><Upload size={14} className="me-1" />Periksa File</>}
                    </Button>
                )}
                {tahap === 'pratinjau' && (
                    <Button color="primary" disabled={!pratinjau?.siap} onClick={simpan}>
                        {proses ? 'Lanjutkan Import' : `Import ${angka(pratinjau?.siap ?? 0)} Pelanggan`}
                    </Button>
                )}
            </ModalFooter>
        </Modal>
    );
}
