<?php

namespace App\Modules\Commerce;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Governance\Ability;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\InterimRights;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Models\Organization;

/** Siapa boleh menjual, melihat, dan membeli. Semua dari penugasan dan keanggotaan di server. */
class ShopAccess
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly InterimRights $interim,
    ) {}

    /** Organisasi yang menunggak atau tidak berjalan tidak memberi izin ini. */
    public function canSell(?User $user, Organization $organization): bool
    {
        return $user !== null && $this->permissions->allows($user, Permission::SellMerchandise, $organization);
    }

    /** Mengirim pesanan yang sudah lunas: penjual, atau pengurus sementara. Membuka produk tidak termasuk. */
    public function canFulfil(User $user, Organization $organization): bool
    {
        return $this->canSell($user, $organization) || $this->interim->can($user, Ability::ShipPaidOrder, $organization);
    }

    public function isMember(?User $user): bool
    {
        return $user?->memberProfile?->status === MemberStatus::Active;
    }

    /** Akun terverifikasi, atau anggota aktif untuk akun lama yang dibuat server. */
    public function canBuy(User $user): bool
    {
        return $user->email_verified_at !== null || $this->isMember($user);
    }

    /** Visibilitas produk membatasi yang melihat, sekaligus yang membeli. */
    public function audienceAllows(?User $user, Product $product): bool
    {
        return match ($product->visibility) {
            'publik' => true,
            'anggota' => $this->isMember($user),
            default => $this->isMember($user)
                && $user->memberProfile->activeMembership?->organization_id === $product->organization_id,
        };
    }

    public function isOpenShop(Organization $organization): bool
    {
        return $organization->status === OrganizationStatus::Active;
    }

    public function canViewProduct(?User $user, Product $product): bool
    {
        return $this->canSell($user, $product->organization)
            || ($product->status === 'aktif' && $this->isOpenShop($product->organization) && $this->audienceAllows($user, $product));
    }

    public function isBuyer(User $user, Order $order): bool
    {
        return $order->buyer_user_id === $user->id;
    }

    /** Pesanan, termasuk alamat: hanya pembeli dan pengurus penjual berizin. */
    public function canViewOrder(User $user, Order $order): bool
    {
        return $this->isBuyer($user, $order) || $this->canFulfil($user, $order->seller);
    }
}
