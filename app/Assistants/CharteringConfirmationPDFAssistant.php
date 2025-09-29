<?php

namespace App\Assistants;

use App\GeonamesCountry;
use Carbon\Carbon;
use Illuminate\Support\Str;

class CharteringConfirmationPDFAssistant extends PdfClient
{
    const PACKAGE_TYPE_MAP = [
        "PACKAGING" => "CARTON",
        "PAPER_ROLLS" => "OTHER"
    ];

    public static function validateFormat(array $lines)
    {
        $type = array_find_key($lines, fn($l) => $l == "CHARTERING CONFIRMATION\r");
        $name = array_find_key($lines, fn($l) => $l == "TRANSALLIANCE TS LTD\r");
        return $type !== null && $name !== null;
    }

    public function processLines(array $lines, ?string $attachment_filename = null)
    {
        if (!static::validateFormat($lines)) {
            throw new \Exception("Invalid Transport Order PDF");
        }
        $attachment_filenames = [mb_strtolower($attachment_filename ?? '')];

        $contact_li = array_find_key($lines, fn($l) => Str::startsWith($l, "Contact: "));
        $contact = explode(': ', $lines[$contact_li], 2)[1];
        $contact_lines = array_slice($lines, $contact_li);
        $email_li = array_find_key($contact_lines, fn($l) => $l == "E-mail :\r");
        $email =  $contact_lines[$email_li + 1];
        $customer = [
            'side' => 'none',
            'details' => [
                'company' => 'TRANSALLIANCE TS LTD',
                'vat_code' => 'GB712061386',
                'email' => $email,
                'contact_person' => $contact,
                'street_address' => 'SUITE 8/9 FARADAY COURT, CENTRUM ONE HUNDRED',
                'city' => 'BURTON UPON TRENT',
                'country' => "GB",
                'postal_code' => 'DE14 2WX'
            ],
        ];
        $reference_li = array_find_key($lines, fn($l) => Str::startsWith($l, "REF.:"));
        $order_reference = explode('.:', $lines[$reference_li], 2)[1];


        $loading_li = array_find_key($lines, fn($l) => $l == "Loading\r");
        $loading_locations[] = $this->extractLocations(array_slice($lines, $loading_li));
        $delivery_li = array_find_key($lines, fn($l) => $l == "Delivery\r");
        $destination_locations[] = $this->extractLocations(array_slice($lines, $delivery_li));

        $cargos = $this->extractCargos($lines);

        $freight_li = array_find_key($lines, fn($l) => $l == "SHIPPING PRICE\r");
        $freight_price = $lines[$freight_li + 1];
        $freight_price = preg_replace('/[^0-9,\.]/', '', $freight_price);
        $freight_price = $this->uncomma($freight_price);
        $freight_currency = 'EUR';

        $data = compact(
            'attachment_filenames',
            'customer',
            'loading_locations',
            'destination_locations',
            'cargos',
            'order_reference',
            'freight_price',
            'freight_currency',
        );

        $this->createOrder($data);
    }

    public function extractLocations(array $lines)
    {
        $date_li = array_find_key($lines, fn($l) => preg_match('/^\d{2}\/\d{2}\/\d{2}$/', trim($l)));
        $date = $lines[$date_li];
        $time_li = array_find_key($lines, fn($l) => preg_match('/^(\d{1,2}h\d{2})\s*-\s*(\d{1,2}h\d{2})$/', trim($l)));
        $time = null;
        if ($time_li) {
            $time = $lines[$time_li];
        }

        $on_date_li =  array_find_key($lines, fn($l) => $l == "ON:\r");
        $lines = array_slice($lines, $on_date_li);
        $company = $lines[2];
        $street = $lines[3];
        $contact_li =  array_find_key($lines, fn($l) => $l == "Contact:\r");
        $company_address = $this->parseCompanyAddress($lines[$contact_li - 1]);
        return [
            'company_address' => [
                'company' => $company,
                'title' => $company,
                'street_address' => $street,
                'city' => $company_address['city'],
                'postal_code' => $company_address['postal_code'],
                'country' => $company_address['country'],
            ],
            'time' => $this->parseDatetime(trim($date), trim($time))
        ];
    }

    public function parseDatetime(string $date, string $time)
    {
        $date_start = null;
        $date_end = null;
        if ($time != null && $date != null) {
            $normalized = str_replace("h", ":", $time);
            list($start, $end) = array_map('trim', explode('-', $normalized));
            $startTime = Carbon::createFromFormat('H:i', $start)->format('H:i');
            $endTime   = Carbon::createFromFormat('H:i', $end)->format('H:i');

            $date_start = Carbon::createFromFormat('d/m/y - H:i', $date . "-" . $startTime)->toIsoString();
            $date_end = Carbon::createFromFormat('d/m/y - H:i', $date . "-" . $endTime)->toIsoString();
        } elseif ($date != null) {
            $date_start = Carbon::createFromFormat('d/m/y - H:i', $date . "-00:00")->toIsoString();
        }

        $output = [
            'datetime_from' => $date_start ?? null,
            'datetime_to' => $date_end ?? null,
        ];

        if ($output['datetime_from'] == $output['datetime_to']) {
            unset($output['datetime_to']);
        }
        return $output;
    }

    public function parseCompanyAddress(string $location)
    {
        $match = preg_match('/([A-Z]{2})-([A-Z]{1,2}\d{1,2}\s?\d[A-Z]{2})\s+(.*)$/ui', $location, $matches);
        if ($match === 0) {
            return [
                'city' => $location,
                'postal_code' => "",
                'country' => "",
            ];
        }
        $country = $matches[1];
        $postal_code  = $matches[2];
        $city    = $matches[3];

        $country = GeonamesCountry::getIso($country);

        return [
            'city' => $city,
            'postal_code' => $postal_code,
            'country' => $country,
        ];
    }

    public function extractCargos(array $lines)
    {
        $cargo_array = [];
        $loading_li = array_find_key($lines, fn($l) => $l == "Loading\r");
        $lines = array_slice($lines, $loading_li);
        $instruction_li = array_find_key($lines, fn($l) => $l == "Instructions\r");
        $package_type = $lines[$instruction_li - 2];

        $lm = $lines[$instruction_li - 6]
            ? $this->uncomma($lines[$instruction_li - 6])
            : null;

        $weight = $lines[$instruction_li - 4]
            ? $this->uncomma($lines[$instruction_li - 4])
            : null;

        $cargo_array[] = [
            'lm' => $lm ?? 1,
            'package_type' => $this->mapPackageType(trim($package_type)),
            'weight' => $weight
        ];
        return $cargo_array;
    }

    public function mapPackageType(string $type)
    {
        $package_type = static::PACKAGE_TYPE_MAP[$type] ?? "OTHER";
        return trans("package_type.{$package_type}");
    }

    function uncomma(string $input)
    {
        $output = str_replace(' ', '', $input);
        $output = str_replace(',', '', $output);
        return (float) $output;
    }
}
