<?php

namespace App\Support\HomeSummary;

use App\Models\StockTransfer;
use App\Models\User;
use App\Support\RestockSuggester;

/**
 * Siapa boleh approve / reject / received sebuah StockTransfer dari seksyen "Tindakan Stok" pada /home:
 *  - approve = naikkan Requested -> In Transit (barang dihantar): staf cawangan PENGHANTAR (from_store). Sentiasa ada pada transfer Requested -
 *    walaupun cermin JEMiSys sudah menunjukkan barang dalam transit, penghantar boleh mengemas kini status m9os;
 *  - reject  = batal selagi Requested: staf cawangan PENGHANTAR - TETAPI tidak bila cermin JEMiSys sudah menunjukkan barang dalam transit
 *    (membatalkan rekod m9os tidak menarik balik penghantaran sebenar); hanya pemegang Cancel:StockTransfer boleh membetulkan kesilapan;
 *  - received = tanda diterima: staf cawangan PENERIMA (to_store). Sah bila transfer In Transit, ATAU masih Requested tetapi cermin JEMiSys
 *    menunjukkan semua piece sudah dalam transit (status m9os belum dikemas kini staf);
 *  - pemegang kebenaran Shield Advance:StockTransfer (approve & received) / Cancel:StockTransfer (reject, termasuk selepas In Transit)
 *    boleh melakukannya bagi mana-mana cawangan (manager, ceo, super_admin).
 *
 * Kebenaran Shield disemak melalui NAMA kebenaran (bukan polisi `advance`/`cancel`) - polisi StockTransferPolicy sudah tiada kaedah itu.
 */
class StockTransferHomeAccess
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const RECEIVE = 'receive';

    /**
     * @param  string|null  $evidenceState  keadaan daripada TransferReconciler (null = tiada bukti cermin: ikut status m9os sahaja)
     * @return array{approve: bool, reject: bool, receive: bool}
     */
    public static function allowed(User $user, StockTransfer $transfer, ?string $evidenceState = null): array
    {
        $shipped = $evidenceState === TransferReconciler::STATE_IN_TRANSIT;
        $store = RestockSuggester::normalize($user->store_code);
        $isSender = $store !== '' && $store === RestockSuggester::normalize($transfer->from_store);
        $isReceiver = $store !== '' && $store === RestockSuggester::normalize($transfer->to_store);
        $advance = $user->isSuperAdmin() || $user->can('Advance:StockTransfer');
        $cancel = $user->isSuperAdmin() || $user->can('Cancel:StockTransfer');

        return [
            self::APPROVE => $transfer->status === StockTransfer::STATUS_REQUESTED && ($advance || $isSender),
            self::REJECT => match ($transfer->status) {
                StockTransfer::STATUS_REQUESTED => $cancel || ($isSender && ! $shipped),
                StockTransfer::STATUS_IN_TRANSIT => $cancel,
                default => false,
            },
            self::RECEIVE => ($transfer->status === StockTransfer::STATUS_IN_TRANSIT || ($transfer->status === StockTransfer::STATUS_REQUESTED && $shipped)) && ($advance || $isReceiver),
        ];
    }

    public static function can(User $user, StockTransfer $transfer, string $action, ?string $evidenceState = null): bool
    {
        return self::allowed($user, $transfer, $evidenceState)[$action] ?? false;
    }
}
