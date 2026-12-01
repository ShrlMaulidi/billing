import { useState } from 'react';
import { Users } from 'react-feather';
import { Button, Modal, ModalBody, ModalFooter, ModalHeader } from 'reactstrap';
import CrudPage from '../../Components/CrudPage';
import { ActionButton, StatusBadge } from '../../Components/ui';
import { angka } from '../../lib/format';
import { deleteFrom, saveTo, useBisa } from '../../lib/ui';

const BASE = '/kelola-data/branch';

/**
 * Branch marketing: kantor / tim sales internal perusahaan. Anggota tim = user ber-role Sales Branch (User › Manajemen
 * User); klien di Data Klien memilih branch & sales yang membawanya.
 */
export default function Branch({ rows }) {
    const bisa = useBisa();
    const [tim, setTim] = useState(null); // branch yang daftar timnya dibuka

    return (
        <>
            <CrudPage
                title="Branch Marketing" rows={rows} filterFields={[]} deleteLabel={(r) => `${r.nama} (${r.kode})`}
                defaults={{ status: 'aktif' }}
                onSave={saveTo(BASE)} onDelete={deleteFrom(BASE)}
                canAdd={bisa('kelola_data.branch.create')} canEdit={bisa('kelola_data.branch.update')} canDelete={bisa('kelola_data.branch.delete')}
                before={(
                    <p className="f-light small mb-3">
                        Branch adalah tim marketing internal (bukan cabang klien). Tambahkan tim sales lewat <strong>User › Manajemen User</strong> dengan role <strong>Sales Branch</strong> (berbeda dengan role Sales untuk pelanggan rumahan),
                        lalu pilih branch & sales saat menambah klien di <strong>Data Klien</strong>.
                    </p>
                )}
                rowActions={(r) => <ActionButton icon={Users} label="Lihat Tim Sales" color="info" onClick={() => setTim(r)} />}
                columns={[
                    { key: 'kode', label: 'Kode' }, { key: 'nama', label: 'Nama Branch', kartu: 'judul' },
                    { key: 'kepala', label: 'Kepala Branch', render: (r) => r.kepala || '-' }, { key: 'tlp', label: 'Tlp', render: (r) => r.tlp || '-' },
                    { key: 'jumlah_sales', label: 'Sales Aktif', align: 'end', render: (r) => angka(r.jumlah_sales) },
                    { key: 'jumlah_klien', label: 'Jml Klien', align: 'end', render: (r) => angka(r.jumlah_klien) },
                    { key: 'status', label: 'Status', render: (r) => <StatusBadge value={r.status} /> },
                ]}
                fields={[
                    { name: 'kode', label: 'Kode Branch', required: true, placeholder: 'BR-GRT' },
                    { name: 'nama', label: 'Nama Branch', required: true, placeholder: 'Branch Garut' },
                    { name: 'kepala', label: 'Kepala Branch' },
                    { name: 'tlp', label: 'Tlp', type: 'tel' },
                    { name: 'alamat', label: 'Alamat Kantor', type: 'textarea', col: 'col-12' },
                    { name: 'status', label: 'Status', type: 'radio', required: true, options: [{ value: 'aktif', label: 'Aktif' }, { value: 'tidak_aktif', label: 'Tidak Aktif' }], col: 'col-12' },
                ]}
            />
            <Modal isOpen={!!tim} toggle={() => setTim(null)} centered scrollable>
                <ModalHeader toggle={() => setTim(null)}>Tim Sales · {tim?.nama}</ModalHeader>
                <ModalBody>
                    {tim?.tim.length ? (
                        <div className="ingatkan-daftar">
                            {tim.tim.map((s) => (
                                <div key={s.id} className={`ingatkan-baris ${s.status === 'aktif' ? '' : 'is-lewat'}`}>
                                    <div className="min-w-0"><strong>{s.nama}</strong>{s.status !== 'aktif' && <small className="f-light"> · nonaktif</small>}</div>
                                    <span className="small f-light flex-shrink-0">{angka(s.jumlah_klien)} klien</span>
                                </div>
                            ))}
                        </div>
                    ) : <p className="f-light mb-0">Belum ada sales di branch ini. Tambahkan lewat User › Manajemen User dengan role Sales Branch.</p>}
                </ModalBody>
                <ModalFooter><Button color="light" onClick={() => setTim(null)}>Tutup</Button></ModalFooter>
            </Modal>
        </>
    );
}
