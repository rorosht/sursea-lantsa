<?php

namespace App\Services;

class CargoItemParser
{
    /**
     * Parse dynamic cargo_name[] / cargo_qty[] rows (or fallback items/qty) and enforce the 255-char limit.
     *
     * @param  array<string, mixed>  $formData
     * @return array{items: string, qty: int, error: ?string}
     */
    public static function parse(array $formData, bool $allowFallbackItem = true): array
    {
        $parsedItems = [];
        $totalQuantity = 0;

        $cargoNames = [];
        if (isset($formData['cargo_name']) && is_array($formData['cargo_name'])) {
            $cargoNames = $formData['cargo_name'];
        }

        foreach ($cargoNames as $index => $cargoName) {
            $trimmedName = trim((string) $cargoName);
            if ($trimmedName === '') {
                continue;
            }
            $cargoQuantity = isset($formData['cargo_qty'][$index]) ? (int) $formData['cargo_qty'][$index] : 1;
            if ($cargoQuantity < 1) {
                $cargoQuantity = 1;
            }
            $parsedItems[] = $trimmedName.' ('.$cargoQuantity.')';
            $totalQuantity += $cargoQuantity;
        }

        if (empty($parsedItems)) {
            if (! $allowFallbackItem) {
                return ['items' => '', 'qty' => 0, 'error' => 'Please enter at least one cargo item.'];
            }

            $itemsDescription = trim((string) ($formData['items'] ?? 'General Cargo'));
            if ($itemsDescription === '') {
                $itemsDescription = 'General Cargo';
            }
            $totalQuantity = isset($formData['qty']) ? (int) $formData['qty'] : 1;
            if ($totalQuantity < 1) {
                $totalQuantity = 1;
            }
        } else {
            $itemsDescription = implode(', ', $parsedItems);
        }

        if (strlen($itemsDescription) > 255) {
            return [
                'items' => $itemsDescription,
                'qty' => $totalQuantity,
                'error' => 'Combined cargo description exceeds the 255-character limit.',
            ];
        }

        return [
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'error' => null,
        ];
    }
}
