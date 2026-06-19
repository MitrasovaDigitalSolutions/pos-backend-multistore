<?php

namespace Database\Seeders;

use App\Models\Member;
use Illuminate\Database\Seeder;

class MemberSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $members = [
            [
                'kode' => 'MBR000001',
                'nama' => 'Budi Santoso',
                'email' => 'budi.santoso@example.com',
                'nomor_telepon' => '081234567890',
                'alamat' => 'Jl. Merdeka No. 10, Jakarta',
                'tanggal_lahir' => '1990-05-12',
                'jenis_kelamin' => 'L',
                'poin' => 120,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000002',
                'nama' => 'Siti Aminah',
                'email' => 'siti.aminah@example.com',
                'nomor_telepon' => '081298765432',
                'alamat' => 'Jl. Sudirman No. 25, Bandung',
                'tanggal_lahir' => '1994-08-21',
                'jenis_kelamin' => 'P',
                'poin' => 85,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000003',
                'nama' => 'Andi Pratama',
                'email' => 'andi.pratama@example.com',
                'nomor_telepon' => '082112223333',
                'alamat' => 'Jl. Diponegoro No. 7, Surabaya',
                'tanggal_lahir' => '1988-02-03',
                'jenis_kelamin' => 'L',
                'poin' => 250,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000004',
                'nama' => 'Dewi Lestari',
                'email' => 'dewi.lestari@example.com',
                'nomor_telepon' => '083145678901',
                'alamat' => 'Jl. Ahmad Yani No. 18, Yogyakarta',
                'tanggal_lahir' => '1997-11-30',
                'jenis_kelamin' => 'P',
                'poin' => 40,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000005',
                'nama' => 'Rizky Maulana',
                'email' => 'rizky.maulana@example.com',
                'nomor_telepon' => '085677889900',
                'alamat' => 'Jl. Gajah Mada No. 3, Semarang',
                'tanggal_lahir' => '1992-04-17',
                'jenis_kelamin' => 'L',
                'poin' => 0,
                'status' => 'inactive',
            ],
            [
                'kode' => 'MBR000006',
                'nama' => 'Maya Putri',
                'email' => 'maya.putri@example.com',
                'nomor_telepon' => '087812345678',
                'alamat' => 'Jl. Pahlawan No. 42, Malang',
                'tanggal_lahir' => '1996-09-09',
                'jenis_kelamin' => 'P',
                'poin' => 175,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000007',
                'nama' => 'Agus Saputra',
                'email' => null,
                'nomor_telepon' => '089612345678',
                'alamat' => 'Jl. Veteran No. 11, Denpasar',
                'tanggal_lahir' => '1985-12-01',
                'jenis_kelamin' => 'L',
                'poin' => 60,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000008',
                'nama' => 'Nina Kartika',
                'email' => 'nina.kartika@example.com',
                'nomor_telepon' => null,
                'alamat' => 'Jl. Imam Bonjol No. 9, Medan',
                'tanggal_lahir' => '1999-01-24',
                'jenis_kelamin' => 'P',
                'poin' => 15,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000009',
                'nama' => 'Hendra Wijaya',
                'email' => 'hendra.wijaya@example.com',
                'nomor_telepon' => '081377766655',
                'alamat' => null,
                'tanggal_lahir' => null,
                'jenis_kelamin' => 'L',
                'poin' => 320,
                'status' => 'active',
            ],
            [
                'kode' => 'MBR000010',
                'nama' => 'Putri Maharani',
                'email' => 'putri.maharani@example.com',
                'nomor_telepon' => '082344556677',
                'alamat' => 'Jl. Asia Afrika No. 20, Bandung',
                'tanggal_lahir' => '1993-07-14',
                'jenis_kelamin' => 'P',
                'poin' => 5,
                'status' => 'inactive',
            ],
        ];

        foreach ($members as $member) {
            Member::query()->updateOrCreate(
                ['kode' => $member['kode']],
                $member
            );
        }
    }
}
