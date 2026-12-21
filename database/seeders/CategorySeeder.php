<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * Built-in expense categories, English + Urdu. Safe to run again:
 * existing ones are updated, not duplicated.
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            // key, English, Urdu, budget group, icon, order
            ['rent', 'Rent', 'کرایہ', 'rent', 'home', 10],
            ['groceries', 'Groceries', 'سودا', 'groceries_daily', 'basket', 20],
            ['milk_daily', 'Milk & daily', 'دودھ اور روزمرہ', 'groceries_daily', 'milk', 21],
            ['meat_sabzi', 'Meat, sabzi & fruit', 'گوشت، سبزی، پھل', 'groceries_daily', 'carrot', 22],
            ['household_supplies', 'Household supplies', 'گھریلو سامان', 'groceries_daily', 'spray', 23],
            ['electricity', 'Electricity', 'بجلی', 'bills', 'bolt', 30],
            ['gas', 'Gas', 'گیس', 'bills', 'flame', 31],
            ['water', 'Water', 'پانی', 'bills', 'droplet', 32],
            ['internet_mobile', 'Internet & mobile', 'انٹرنیٹ اور موبائل', 'bills', 'wifi', 33],
            ['school_fees', 'School fees', 'اسکول فیس', 'school', 'school', 40],
            ['tuition_books', 'Tuition & books', 'ٹیوشن اور کتابیں', 'school', 'book', 41],
            ['transport', 'Petrol & transport', 'پیٹرول اور سفر', 'transport', 'car', 50],
            ['health', 'Doctor & medicine', 'ڈاکٹر اور دوائی', 'health', 'first-aid-kit', 60],
            ['clothing', 'Clothes & shoes', 'کپڑے اور جوتے', 'other', 'shirt', 70],
            ['domestic_help', 'Domestic help', 'ماسی / ملازم', 'other', 'user', 71],
            ['eating_out', 'Eating out', 'باہر کھانا', 'other', 'tools-kitchen', 72],
            ['family_events', 'Weddings & gifts', 'شادی اور تحفے', 'other', 'gift', 73],
            ['charity', 'Sadqa & charity', 'صدقہ و خیرات', 'other', 'heart-handshake', 74],
            ['repairs', 'Repairs', 'مرمت', 'other', 'tool', 75],
            ['other', 'Other', 'دیگر', 'other', 'dots', 99],
        ];

        foreach ($categories as [$key, $en, $ur, $group, $icon, $order]) {
            Category::withoutGlobalScopes()->updateOrCreate(
                ['household_id' => null, 'key' => $key],
                [
                    'name_en' => $en,
                    'name_ur' => $ur,
                    'budget_group' => $group,
                    'icon' => $icon,
                    'sort_order' => $order,
                ],
            );
        }
    }
}
