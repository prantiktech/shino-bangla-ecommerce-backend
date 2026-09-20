<?php

namespace Database\Seeders;

use App\Enums\LocationLevel;
use App\Models\Location;
use Illuminate\Database\Seeder;

/**
 * The eight divisions of Bangladesh and their 64 districts, in English and
 * Bangla, for addresses and delivery zones.
 *
 * Idempotent: it fills in what is missing and leaves the rest alone, so it is
 * safe on every deploy.
 */
class BangladeshLocationSeeder extends Seeder
{
    /**
     * Division => district => Bangla name.
     *
     * @var array<string, array{bn: string, districts: array<string, string>}>
     */
    protected const array DIVISIONS = [
        'Barishal' => ['bn' => 'বরিশাল', 'districts' => [
            'Barguna' => 'বরগুনা', 'Barishal' => 'বরিশাল', 'Bhola' => 'ভোলা', 'Jhalokati' => 'ঝালকাঠি',
            'Patuakhali' => 'পটুয়াখালী', 'Pirojpur' => 'পিরোজপুর',
        ]],
        'Chattogram' => ['bn' => 'চট্টগ্রাম', 'districts' => [
            'Bandarban' => 'বান্দরবান', 'Brahmanbaria' => 'ব্রাহ্মণবাড়িয়া', 'Chandpur' => 'চাঁদপুর',
            'Chattogram' => 'চট্টগ্রাম', 'Cumilla' => 'কুমিল্লা', 'Cox\'s Bazar' => 'কক্সবাজার',
            'Feni' => 'ফেনী', 'Khagrachhari' => 'খাগড়াছড়ি', 'Lakshmipur' => 'লক্ষ্মীপুর',
            'Noakhali' => 'নোয়াখালী', 'Rangamati' => 'রাঙ্গামাটি',
        ]],
        'Dhaka' => ['bn' => 'ঢাকা', 'districts' => [
            'Dhaka' => 'ঢাকা', 'Faridpur' => 'ফরিদপুর', 'Gazipur' => 'গাজীপুর', 'Gopalganj' => 'গোপালগঞ্জ',
            'Kishoreganj' => 'কিশোরগঞ্জ', 'Madaripur' => 'মাদারীপুর', 'Manikganj' => 'মানিকগঞ্জ',
            'Munshiganj' => 'মুন্সিগঞ্জ', 'Narayanganj' => 'নারায়ণগঞ্জ', 'Narsingdi' => 'নরসিংদী',
            'Rajbari' => 'রাজবাড়ী', 'Shariatpur' => 'শরীয়তপুর', 'Tangail' => 'টাঙ্গাইল',
        ]],
        'Khulna' => ['bn' => 'খুলনা', 'districts' => [
            'Bagerhat' => 'বাগেরহাট', 'Chuadanga' => 'চুয়াডাঙ্গা', 'Jashore' => 'যশোর', 'Jhenaidah' => 'ঝিনাইদহ',
            'Khulna' => 'খুলনা', 'Kushtia' => 'কুষ্টিয়া', 'Magura' => 'মাগুরা', 'Meherpur' => 'মেহেরপুর',
            'Narail' => 'নড়াইল', 'Satkhira' => 'সাতক্ষীরা',
        ]],
        'Mymensingh' => ['bn' => 'ময়মনসিংহ', 'districts' => [
            'Jamalpur' => 'জামালপুর', 'Mymensingh' => 'ময়মনসিংহ', 'Netrokona' => 'নেত্রকোণা', 'Sherpur' => 'শেরপুর',
        ]],
        'Rajshahi' => ['bn' => 'রাজশাহী', 'districts' => [
            'Bogura' => 'বগুড়া', 'Chapai Nawabganj' => 'চাঁপাইনবাবগঞ্জ', 'Joypurhat' => 'জয়পুরহাট',
            'Naogaon' => 'নওগাঁ', 'Natore' => 'নাটোর', 'Pabna' => 'পাবনা', 'Rajshahi' => 'রাজশাহী', 'Sirajganj' => 'সিরাজগঞ্জ',
        ]],
        'Rangpur' => ['bn' => 'রংপুর', 'districts' => [
            'Dinajpur' => 'দিনাজপুর', 'Gaibandha' => 'গাইবান্ধা', 'Kurigram' => 'কুড়িগ্রাম', 'Lalmonirhat' => 'লালমনিরহাট',
            'Nilphamari' => 'নীলফামারী', 'Panchagarh' => 'পঞ্চগড়', 'Rangpur' => 'রংপুর', 'Thakurgaon' => 'ঠাকুরগাঁও',
        ]],
        'Sylhet' => ['bn' => 'সিলেট', 'districts' => [
            'Habiganj' => 'হবিগঞ্জ', 'Moulvibazar' => 'মৌলভীবাজার', 'Sunamganj' => 'সুনামগঞ্জ', 'Sylhet' => 'সিলেট',
        ]],
    ];

    public function run(): void
    {
        foreach (self::DIVISIONS as $name => $division) {
            $parent = Location::query()->firstOrCreate(
                ['level' => LocationLevel::Division, 'name' => $name],
                ['name_bn' => $division['bn']],
            );

            foreach ($division['districts'] as $district => $bangla) {
                Location::query()->firstOrCreate(
                    ['level' => LocationLevel::District, 'parent_id' => $parent->id, 'name' => $district],
                    ['name_bn' => $bangla],
                );
            }
        }
    }
}
