import { useMemo, useRef, useState } from 'react';
import { AlertTriangle, CheckCircle, Power, Square, WifiOff, XCircle } from 'react-feather';
import { Button, Modal, ModalBody, ModalFooter, ModalHeader, Progress, Spinner } from 'reactstrap';
import { api } from '../lib/ui';

/* Sama dengan PelangganController::ON_OFF_PER_PERMINTAAN */
const PER_PERMINTAAN = 10;
export const MAKS_ON_OFF = 200;

const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));

const AKSI = {
    isolir: {
        judul: 'Off-kan Internet', tombol: 'Off-kan', kalimat: 'diputus (Off / isolir)', warna: 'danger', ikon: WifiOff, url: '/pelanggan/isolir-massal',
        peringatan: 'Internet pelanggan ini akan diputus: PPPoE/Hotspot dipindah ke profile isolir dan sesinya diputus, Static/IP Binding dimasukkan ke address-list ISOLIR.',
    },
    aktifkan: {
        judul: 'On-kan Internet', tombol: 'On-kan', kalimat: 'dinyalakan kembali (On)', warna: 'success', ikon: Power, url: '/pelanggan/aktifkan-massal',
        peringatan: 'Internet pelanggan ini akan dinyalakan kembali ke profile asalnya (atau profile paket). Pelanggan yang profile asalnya tidak diketahui akan gagal dan perlu di-On-kan satu per satu.',
    },
};

/**
 * Off / On banyak pelanggan sekaligus (yang dicentang di Pelanggan On / Pelanggan Off). Dikirim per PER_PERMINTAAN
 * pelanggan ke server, yang memeriksa hak akses, cabang, & status tiap pelanggan. Bila router tidak bisa dihubungi,
 * pelanggan lain di router itu langsung dilewati. Halaman harus tetap terbuka sampai selesai; bisa dihentikan kapan saja.
 */
export default function OnOffMassal({ rows, aksi, onTutup }) {
    const a = AKSI[aksi];
    const [tahap, setTahap] = useState('siap'); // siap | proses | selesai
    const [hasil, setHasil] = useState({}); // id => { status: 'proses'|'berhasil'|'gagal'|'dilewati', pesan }
    const berhenti = useRef(false);
    const [menghentikan, setMenghentikan] = useState(false);

    const { kirim, lewat } = useMemo(() => {
        const k = [];
        const l = [];
        rows.forEach((p) => (p.router_id ? k.push(p) : l.push({ p, alasan: 'Belum dihubungkan ke router' })));
        return { kirim: k.slice(0, MAKS_ON_OFF), lewat: [...l, ...k.slice(MAKS_ON_OFF).map((p) => ({ p, alasan: `Melebihi ${MAKS_ON_OFF} pelanggan sekali proses` }))] };
    }, [rows]);

    const jumlah = (s) => Object.values(hasil).filter((h) => h.status === s).length;
    const selesaiKe = jumlah('berhasil') + jumlah('gagal') + jumlah('dilewati');

    const mulai = async () => {
        berhenti.current = false;
        setTahap('proses');
        const set = (perId) => setHasil((lama) => ({ ...lama, ...perId }));
        const routerPutus = {};

        for (let i = 0; i < kirim.length; i += PER_PERMINTAAN) {
            const potong = kirim.slice(i, i + PER_PERMINTAAN);
            if (berhenti.current) {
                set(Object.fromEntries(potong.map((p) => [p.id, { status: 'dilewati', pesan: 'Dihentikan' }])));
                continue;
            }
            // Router yang sudah gagal dihubungi tidak dicoba lagi
            const kirimKe = potong.filter((p) => !routerPutus[p.router_id]);
            set(Object.fromEntries(potong.map((p) => [p.id, routerPutus[p.router_id] ? { status: 'gagal', pesan: routerPutus[p.router_id] } : { status: 'proses' }])));
            if (!kirimKe.length) continue;

            try {
                const { hasil: perPelanggan } = await api('POST', a.url, { ids: kirimKe.map((p) => p.id) });
                set(Object.fromEntries(perPelanggan.map((h) => [h.id, { status: h.berhasil ? 'berhasil' : 'gagal', pesan: h.pesan }])));
                perPelanggan.filter((h) => h.router_putus).forEach((h) => {
                    const p = kirimKe.find((x) => x.id === h.id);
                    routerPutus[p.router_id] = `Router ${p.router?.nama_router ?? ''} tidak bisa dihubungi: ${h.pesan}`;
                });
            } catch (err) {
                if (err.status === 429) {
                    // Batas permintaan ke router: tunggu lalu ulangi kelompok yang sama
                    await tunggu(15000);
                    i -= PER_PERMINTAAN;
                    continue;
                }
                set(Object.fromEntries(kirimKe.map((p) => [p.id, { status: 'gagal', pesan: err.message }])));
            }
        }
        setTahap('selesai');
    };

    const tutup = () => {
        if (tahap === 'proses') return;
        onTutup(jumlah('berhasil') > 0);
    };

    const ikon = (h) => {
        if (!h) return <span className="f-light small">Menunggu</span>;
        if (h.status === 'proses') return <Spinner size="sm" />;
        if (h.status === 'berhasil') return <CheckCircle size={16} className="text-success" />;
        if (h.status === 'gagal') return <XCircle size={16} className="text-danger" />;
        return <span className="f-light small">Dilewati</span>;
    };

    return (
        <Modal isOpen toggle={tutup} centered scrollable size="lg" backdrop={tahap === 'proses' ? 'static' : true} keyboard={tahap !== 'proses'}>
            <ModalHeader toggle={tahap === 'proses' ? undefined : tutup}>{a.judul} ({rows.length} pelanggan)</ModalHeader>
            <ModalBody>
                {tahap === 'siap' && (
                    <>
                        <p className="mb-2"><strong>{kirim.length}</strong> pelanggan akan {a.kalimat}.{lewat.length > 0 && <> <strong>{lewat.length}</strong> dilewati.</>}</p>
                        <div className={`alert alert-light-${aksi === 'isolir' ? 'danger' : 'warning'} d-flex gap-2 py-2`}>
                            <AlertTriangle size={16} className="flex-shrink-0 mt-1" />
                            <span>{a.peringatan} <strong>Jangan tutup halaman ini</strong> sampai selesai.</span>
                        </div>
                    </>
                )}
                {tahap !== 'siap' && (
                    <div className="mb-3">
                        <div className="d-flex flex-wrap justify-content-between gap-1 small mb-1">
                            <span>{tahap === 'selesai' ? 'Selesai' : `Memproses ${Math.min(selesaiKe + 1, kirim.length)} dari ${kirim.length}…`}</span>
                            <span><span className="text-success">{jumlah('berhasil')} berhasil</span> · <span className="text-danger">{jumlah('gagal')} gagal</span></span>
                        </div>
                        <Progress value={kirim.length ? (selesaiKe / kirim.length) * 100 : 100} color={tahap === 'selesai' ? 'success' : 'primary'} />
                    </div>
                )}
                <div className="ingatkan-daftar">
                    {kirim.map((p) => (
                        <div key={p.id} className="ingatkan-baris">
                            <div className="min-w-0">
                                <strong>{p.nama}</strong> <small className="f-light">{p.id_pelanggan ?? ''} · {p.cabang} · {p.router?.nama_router ?? '-'}</small>
                                {hasil[p.id]?.pesan && <div className={`small ${hasil[p.id].status === 'gagal' ? 'text-danger' : 'f-light'}`}>{hasil[p.id].pesan}</div>}
                            </div>
                            <div className="flex-shrink-0">{tahap === 'siap' ? <a.ikon size={14} className="f-light" /> : ikon(hasil[p.id])}</div>
                        </div>
                    ))}
                    {lewat.map(({ p, alasan }) => (
                        <div key={p.id} className="ingatkan-baris is-lewat">
                            <div className="min-w-0"><strong>{p.nama}</strong> <small className="f-light">{p.id_pelanggan ?? ''}</small><div className="small f-light">{alasan}</div></div>
                            <span className="f-light small flex-shrink-0">Dilewati</span>
                        </div>
                    ))}
                </div>
            </ModalBody>
            <ModalFooter>
                {tahap === 'siap' && (
                    <>
                        <Button color="light" onClick={tutup}>Batal</Button>
                        <Button color={a.warna} onClick={mulai} disabled={!kirim.length}><a.ikon size={14} className="me-1" />Ya, {a.tombol} {kirim.length} Pelanggan</Button>
                    </>
                )}
                {tahap === 'proses' && (
                    <Button color="danger" outline onClick={() => { berhenti.current = true; setMenghentikan(true); }} disabled={menghentikan}>
                        <Square size={13} className="me-1" />{menghentikan ? 'Menghentikan…' : 'Hentikan'}
                    </Button>
                )}
                {tahap === 'selesai' && <Button color="primary" onClick={tutup}>Tutup</Button>}
            </ModalFooter>
        </Modal>
    );
}
