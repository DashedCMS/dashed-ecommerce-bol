<?php

namespace Dashed\DashedEcommerceBol\PersonalData;

use Illuminate\Database\Eloquent\Builder;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Models\BolOrderDetail;
use Dashed\DashedCore\PersonalData\PersonalDataExport;
use Dashed\DashedCore\PersonalData\PersonalDataFinding;
use Dashed\DashedCore\PersonalData\PersonalDataSubject;
use Dashed\DashedCore\PersonalData\PersonalDataProvider;

class BolPersonalDataProvider extends PersonalDataProvider
{
    public function key(): string
    {
        return 'dashed-ecommerce-bol';
    }

    public function label(): string
    {
        return __('Bol');
    }

    /** Vóór de webshop (50): die anonimiseert het e-mailadres waarop we de orders zoeken. */
    public function priority(): int
    {
        return 40;
    }

    public function find(PersonalDataSubject $subject): array
    {
        $count = $this->details($subject)?->count() ?? 0;

        return $count ? [$this->finding($count)] : [];
    }

    public function export(PersonalDataSubject $subject, PersonalDataExport $export): void
    {
        if ($query = $this->details($subject)) {
            $export->add('bol_order_details', $this->rows($query));
        }
    }

    public function erase(PersonalDataSubject $subject): array
    {
        $count = $this->details($subject)?->delete() ?? 0;

        return $count ? [$this->finding($count)] : [];
    }

    private function finding(int $count): PersonalDataFinding
    {
        return PersonalDataFinding::delete('dashed__bol_order_details', __('Factuurgegevens van Bol-bestellingen'), $count);
    }

    private function details(PersonalDataSubject $subject): ?Builder
    {
        if (! $this->hasTable('dashed__bol_order_details')) {
            return null;
        }

        $orderIds = Order::withTrashed()
            ->where(function ($query) use ($subject) {
                $subject->whereEmail($query, 'email');
                if ($subject->hasUsers()) {
                    $query->orWhereIn('user_id', $subject->userIds());
                }
            })
            ->select('id');

        return BolOrderDetail::query()->whereIn('order_id', $orderIds);
    }
}
