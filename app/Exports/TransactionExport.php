<?php

namespace App\Exports;

use App\Models\Transaction;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class TransactionExport implements FromCollection, WithHeadings
{
    public function collection()
    {
        return Transaction::leftJoin('categories', 'transactions.category_id', '=', 'categories.id')
            ->where(function ($query) {
                $query->whereNull('categories.is_savings')
                    ->orWhere('categories.is_savings', false);
            })
            ->select(
                'transactions.id',
                'categories.name as category_name',
                'transactions.type',
                'transactions.amount',
                'transactions.description',
                'transactions.transaction_date'
            )
            ->get();
    }

    public function headings(): array
    {
        return ['ID', 'Kategori', 'Tipe', 'Jumlah', 'Deskripsi', 'Tanggal Transaksi'];
    }
}
