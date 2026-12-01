import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import {
    ArrowDownCircle, ArrowUpCircle, Bell, Clock, PieChart, LifeBuoy, Box, Briefcase, CheckCircle, Circle, CreditCard, Database, FileText, GitBranch, Key, List, LogOut, Map, MapPin, Menu, Percent, Server, Shield,
    ShoppingBag, Slash, UploadCloud, User, UserCheck, Users, UserX, X, XCircle, Zap,
} from 'react-feather';
import { MENU, menuUntuk } from '../lib/menu';
import { useBisa } from '../lib/ui';
import useGeserTutup from './useGeserTutup';

// Menu utama di navbar bawah (mobile); label dipersingkat agar muat di layar kecil
const PRIMARY = [
    { href: '/dashboard', label: 'Dash' },
    { href: '/dashboard-cabang', label: 'Cabang' },
    { href: '/income-summary', label: 'Income' },
    { href: '/laporan', label: 'Laporan' },
];

const SHEET_ICON = {
    '/pelanggan/data': Users, '/pelanggan/on': UserCheck, '/pelanggan/off': UserX, '/pelanggan/lunas': CheckCircle, '/pelanggan/belum-lunas': XCircle, '/pelanggan/berhenti': Slash, '/pelanggan/prorate': Percent,
    '/kelola-data/kartu-member': CreditCard, '/kelola-data/cabang': MapPin, '/kelola-data/area': Map, '/kelola-data/branch': Briefcase, '/kelola-data/pajak': Percent,
    '/kelola-data/paket': Box, '/kelola-data/router': Server, '/kelola-data/rekening': Database, '/kelola-data/notifikasi': Bell,
    '/kelola-data/pph': UploadCloud, '/kelola-data/auto-isolir': Clock, '/kelola-data/tunnel': GitBranch, '/transaksi/penarikan-saldo': ArrowUpCircle,
    '/transaksi/setor-kewajiban': ArrowDownCircle, '/transaksi/pengeluaran': ShoppingBag, '/payment-gateway': Zap, '/logs': List,
    '/user/manajemen': Users, '/user/hak-akses': Shield, '/data-pelanggan': Users, '/tiket': LifeBuoy, '/user/akun-pelanggan': UserCheck,
    '/laporan/dashboard': PieChart, '/laporan/mitra': FileText, '/laporan/pemerintah': FileText, '/laporan/korporat': FileText, '/laporan/shafa-net': FileText,
};

// Sisa menu sidebar (selain menu utama), dikelompokkan seperti di sidebar
const sectionsOf = (menu) => menu.flatMap((group) => {
    const singles = group.items.filter((i) => !i.children && !PRIMARY.some((p) => p.href === i.href));
    return [
        ...(singles.length ? [{ title: group.title, items: singles }] : []),
        ...group.items.filter((i) => i.children)
            .map((i) => ({ title: i.title, items: i.children.filter((c) => !PRIMARY.some((p) => p.href === c.href)) }))
            .filter((s) => s.items.length),
    ];
});

export default function MobileNav() {
    const { url, props } = usePage();
    const bisa = useBisa();
    const sections = useMemo(() => sectionsOf(menuUntuk(bisa, !props.auth.user?.id_lokasi)), [props.auth]); // eslint-disable-line react-hooks/exhaustive-deps
    // Submenu ikut dicari (mis. Laporan › Semua Laporan di navbar bawah) dengan ikon induknya
    const allItems = MENU.flatMap((g) => g.items.flatMap((i) => (i.children ? i.children.map((c) => ({ ...c, icon: i.icon })) : [i])));
    const primary = PRIMARY.filter((p) => bisa(allItems.find((i) => i.href === p.href)?.izin));
    const sheetHrefs = [...sections.flatMap((s) => s.items.map((i) => i.href)), '/profil'];
    const path = url.split('?')[0];
    const isActive = (href) => path === href || path.startsWith(`${href}/`);
    const [open, setOpen] = useState(false);
    // Panel menu bisa ditutup dengan menggeser ke bawah
    const { panelRef, backdropRef, sentuh } = useGeserTutup(() => setOpen(false));

    // Tutup panel saat pindah halaman, tombol Esc, dan kunci scroll halaman selama terbuka
    useEffect(() => router.on('navigate', () => setOpen(false)), []);
    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => e.key === 'Escape' && setOpen(false);
        document.addEventListener('keydown', onKey);
        document.body.style.overflow = 'hidden';
        return () => { document.removeEventListener('keydown', onKey); document.body.style.overflow = ''; };
    }, [open]);

    return (
        <>
            <nav className="mnav" aria-label="Navigasi utama">
                <div className="mnav-pill">
                    {primary.map((p) => {
                        const item = allItems.find((i) => i.href === p.href);
                        return (
                            <Link key={p.href} href={p.href} prefetch className={`mnav-item ${isActive(p.href) ? 'active' : ''}`} aria-label={item.title} aria-current={isActive(p.href) ? 'page' : undefined}>
                                <svg><use href={`/cuba/svg/sprite.svg#stroke-${item.icon}`} /></svg>
                                <span>{p.label}</span>
                            </Link>
                        );
                    })}
                </div>
                <button type="button" className={`mnav-menu ${open || sheetHrefs.includes(path) ? 'active' : ''}`} onClick={() => setOpen(true)} aria-haspopup="dialog" aria-expanded={open}>
                    {/* Titik merah: ada tiket baru di menu lainnya */}
                    {props.tiketBaru > 0 && <span className="mnav-dot" aria-label={`${props.tiketBaru} tiket baru`} />}
                    <Menu />
                    <span>Menu</span>
                </button>
            </nav>

            <div ref={backdropRef} className={`msheet-backdrop ${open ? 'show' : ''}`} onClick={() => setOpen(false)} aria-hidden="true" />
            <div ref={panelRef} className={`msheet ${open ? 'show' : ''}`} role="dialog" aria-modal="true" aria-label="Menu lainnya" aria-hidden={!open} {...sentuh}>
                <div className="msheet-handle" />
                <div className="msheet-head">
                    <h6>Menu Lainnya</h6>
                    <button type="button" className="msheet-close" onClick={() => setOpen(false)} aria-label="Tutup menu"><X size={18} /></button>
                </div>
                <div className="msheet-body">
                    {sections.map((s) => (
                        <section key={s.title}>
                            <div className="msheet-title">{s.title}</div>
                            <div className="msheet-grid">
                                {s.items.map((i) => {
                                    const IconCmp = SHEET_ICON[i.href] ?? Circle;
                                    return (
                                        <Link key={i.href} href={i.href} prefetch className={`msheet-item ${path === i.href ? 'active' : ''}`} tabIndex={open ? 0 : -1}>
                                            <span className="msheet-icon"><IconCmp size={20} />{i.badge && props[i.badge] > 0 && <span className="badge rounded-pill badge-danger msheet-badge">{props[i.badge]}</span>}</span>
                                            <span>{i.title}</span>
                                        </Link>
                                    );
                                })}
                            </div>
                        </section>
                    ))}
                    {/* Dropdown profil di header hanya terbuka lewat hover, jadi tidak terjangkau di layar sentuh */}
                    <section>
                        <div className="msheet-title">Akun</div>
                        <div className="msheet-grid">
                            <Link href="/profil" prefetch className={`msheet-item ${url === '/profil' ? 'active' : ''}`} tabIndex={open ? 0 : -1}>
                                <span className="msheet-icon"><User size={20} /></span>
                                <span>Profil Saya</span>
                            </Link>
                            <Link href="/profil?tab=password" prefetch className={`msheet-item ${url === '/profil?tab=password' ? 'active' : ''}`} tabIndex={open ? 0 : -1}>
                                <span className="msheet-icon"><Key size={20} /></span>
                                <span>Ganti Password</span>
                            </Link>
                            <Link href="/logout" method="post" as="button" className="msheet-item msheet-logout" tabIndex={open ? 0 : -1}>
                                <span className="msheet-icon"><LogOut size={20} /></span>
                                <span>Logout</span>
                            </Link>
                        </div>
                    </section>
                </div>
            </div>
        </>
    );
}
