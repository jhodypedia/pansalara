<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;

/**
 * Normalizes a phone number to E.164, or refuses it.
 *
 * ## Why this is not a regex on the input
 *
 * `07123 456789` and `+447123456789` are the same person. If the platform stores
 * them as given, the suppression list misses one of them and an opted-out contact
 * gets messaged from a different spelling of their own number. So the number is
 * parsed into (country code, national number) and rendered canonically, and the
 * suppression, consent and duplicate checks all run against that one form.
 *
 * ## What it deliberately does not do
 *
 * It does not guess a country when the caller did not supply one and the number has
 * no `+`. Guessing is how `07700900123` becomes a message to the wrong country. An
 * ambiguous number is refused with the country needed, and the caller is expected
 * to pass `default_country` — which the workspace has, in its settings.
 *
 * The length and prefix rules come from E.164 itself (max 15 digits, no leading
 * zero after the country code), not from a per-country table. Per-country
 * validation needs a dataset that must be kept current, and a stale one rejects
 * valid numbers — a false refusal is worse here than accepting a number that
 * WhatsApp itself will reject.
 */
final class PhoneNumber
{
    /**
     * A minimal country-code list: the calling codes that actually exist, as
     * prefixes of 1–3 digits.
     *
     * Not a full table of countries — this is only used to decide where the country
     * code ends when the input starts with `+`. An unknown prefix is refused rather
     * than guessed at.
     *
     * @var list<string>
     */
    private const COUNTRY_CODES = [
        '1', '7',
        '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58',
        '60', '61', '62', '63', '64', '65', '66',
        '81', '82', '84', '86', '90', '91', '92', '93', '94', '95', '98',
        '211', '212', '213', '216', '218', '220', '221', '222', '223', '224', '225', '226', '227', '228', '229',
        '230', '231', '232', '233', '234', '235', '236', '237', '238', '239',
        '240', '241', '242', '243', '244', '245', '246', '248', '249',
        '250', '251', '252', '253', '254', '255', '256', '257', '258', '260', '261', '262', '263', '264', '265', '266', '267', '268', '269',
        '290', '291', '297', '298', '299',
        '350', '351', '352', '353', '354', '355', '356', '357', '358', '359',
        '370', '371', '372', '373', '374', '375', '376', '377', '378', '380', '381', '382', '383', '385', '386', '387', '389',
        '420', '421', '423',
        '500', '501', '502', '503', '504', '505', '506', '507', '508', '509',
        '590', '591', '592', '593', '594', '595', '596', '597', '598', '599',
        '670', '672', '673', '674', '675', '676', '677', '678', '679',
        '680', '681', '682', '683', '685', '686', '687', '688', '689', '690', '691', '692',
        '850', '852', '853', '855', '856',
        '880', '886',
        '960', '961', '962', '963', '964', '965', '966', '967', '968',
        '970', '971', '972', '973', '974', '975', '976', '977',
        '992', '993', '994', '995', '996', '998',
    ];

    /**
     * Normalizes to `+<country><national>`, or throws a 422.
     *
     * @param  string|null  $defaultCountry  ISO-3166 alpha-2, used to resolve a
     *                                       number written in national form
     */
    public function normalize(string $input, ?string $defaultCountry = null): string
    {
        $raw = trim($input);

        if ($raw === '') {
            throw new ApiException(ErrorCode::VALIDATION_ERROR, 'A phone number is required.', [
                'reason' => 'phone_required',
            ]);
        }

        // Everything that is not a digit or a leading `+` is formatting. Spaces,
        // dashes, parentheses and dots are all stripped; a digit from a non-Latin
        // script is not, because `٠` is not `0`.
        $hadPlus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        // `00` is the international prefix in most of the world; it is equivalent
        // to `+` and appears constantly in numbers copied from a phone book.
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        if ($digits === '') {
            throw new ApiException(ErrorCode::VALIDATION_ERROR, 'The phone number contains no digits.', [
                'reason' => 'phone_invalid',
            ]);
        }

        if ($hadPlus) {
            return $this->fromInternational($digits);
        }

        // National form. It can only be resolved with a country, and only a
        // leading zero can be dropped safely: that is the trunk prefix convention,
        // but not every country uses one, so the zero is dropped only when a
        // country is known and the number starts with it.
        if ($defaultCountry === null) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The number has no country code. Send it in international format (e.g. +15551234567) or set a default country.',
                ['reason' => 'country_required'],
            );
        }

        $countryCode = $this->dialCodeFor($defaultCountry);

        if ($countryCode === null) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                sprintf('The default country "%s" is not recognised.', $defaultCountry),
                ['reason' => 'country_unknown', 'country' => $defaultCountry],
            );
        }

        // Strip exactly one trunk zero. Stripping more would corrupt a number
        // whose national part legitimately begins with a zero after the trunk.
        if (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return $this->assemble($countryCode, $digits);
    }

    private function fromInternational(string $digits): string
    {
        foreach (self::COUNTRY_CODES as $code) {
            if (str_starts_with($digits, $code) && strlen($digits) > strlen($code)) {
                return $this->assemble($code, substr($digits, strlen($code)));
            }
        }

        // No known prefix. Refusing is right: rendering it as-is would produce a
        // number that looks valid and is not.
        throw new ApiException(
            ErrorCode::VALIDATION_ERROR,
            'The number does not start with a recognised country code.',
            ['reason' => 'country_unknown'],
        );
    }

    private function assemble(string $countryCode, string $national): string
    {
        if ($national === '' || str_starts_with($national, '0')) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The phone number is not valid after the country code.',
                ['reason' => 'phone_invalid'],
            );
        }

        $e164 = '+'.$countryCode.$national;

        // E.164 caps the whole number, country code included, at 15 digits.
        if (strlen($countryCode.$national) > 15) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The phone number is longer than E.164 permits (15 digits).',
                ['reason' => 'phone_too_long'],
            );
        }

        if (strlen($countryCode.$national) < 7) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The phone number is too short to be a real number.',
                ['reason' => 'phone_too_short'],
            );
        }

        return $e164;
    }

    /**
     * The dialing code for an ISO-3166 alpha-2 country.
     *
     * Only the countries whose trunk convention this class handles are listed. An
     * unlisted country is refused by `normalize` rather than guessed from a
     * partial table.
     */
    public function dialCodeFor(string $iso): ?string
    {
        $iso = strtoupper(trim($iso));

        return self::DIAL_CODES[$iso] ?? null;
    }

    /**
     * @var array<string, string>
     */
    private const DIAL_CODES = [
        'US' => '1', 'CA' => '1',
        'GB' => '44', 'IE' => '353',
        'DE' => '49', 'FR' => '33', 'ES' => '34', 'IT' => '39', 'NL' => '31', 'BE' => '32',
        'AT' => '43', 'CH' => '41', 'PT' => '351', 'SE' => '46', 'NO' => '47', 'DK' => '45',
        'FI' => '358', 'PL' => '48', 'CZ' => '420', 'GR' => '30', 'TR' => '90',
        'AU' => '61', 'NZ' => '64', 'JP' => '81', 'KR' => '82', 'CN' => '86',
        'SG' => '65', 'MY' => '60', 'TH' => '66', 'VN' => '84', 'PH' => '63', 'ID' => '62',
        'IN' => '91', 'PK' => '92', 'BD' => '880', 'LK' => '94', 'NP' => '977',
        'AE' => '971', 'SA' => '966', 'QA' => '974', 'KW' => '965', 'BH' => '973', 'OM' => '968',
        'IL' => '972', 'EG' => '20', 'ZA' => '27', 'NG' => '234', 'KE' => '254', 'GH' => '233',
        'BR' => '55', 'MX' => '52', 'AR' => '54', 'CL' => '56', 'CO' => '57', 'PE' => '51',
        'RU' => '7', 'UA' => '380',
    ];

    /**
     * The digits-only form WhatsApp expects in a JID, e.g. `15551234567`.
     */
    public function toJidUser(string $e164): string
    {
        return ltrim($e164, '+');
    }
}
