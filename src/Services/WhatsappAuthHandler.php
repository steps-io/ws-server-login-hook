<?php

namespace Steps\WsLoginHook\Services;

use Steps\WsLoginHook\Models\OtpRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request as GuzzleRequest;

class WhatsappAuthHandler implements WhatsappAuthHandlerInterface
{
    public function getOtp()
    {
        $otp = rand(1000, 9999);

        if (OtpRequest::where('otp', $otp)->exists()) {
            // If this OTP already exists in cache, recursively call generateOtp to generate a new one
            return $this->getOtp();
        }

        return $otp;
    }

    public function enctyptOtp($id, $otp)
    {
        // Break otp into 3 digits, append id, then 3 digits
        $firstPart = substr($otp, 0, 2);
        $secondPart = substr($otp, 2, 2);
        $idPart = $id;
        $otp = $firstPart.$idPart.$secondPart;

        return $otp;
    }

    public function decryptOtp($otp)
    {
        // Extract the first number found between parentheses in the message
        preg_match('/\((\d+)\)/', $otp, $matches);
        if (! isset($matches[1])) {
            return false;
        }
        $otp = $matches[1];
        // Extract first 3 digits as OTP part, next is the ID, then last 3 digits as OTP part
        $firstPart = substr($otp, 0, 2);
        $idLength = strlen($otp) - 4;
        $idPart = substr($otp, 2, $idLength);
        $secondPart = substr($otp, 2 + $idLength, 2);

        $extractedOtp = $firstPart.$secondPart;
        $extractedId = $idPart;

        if (! $extractedOtp || ! $extractedId) {
            return false;
        }

        return [
            'otp' => $extractedOtp,
            'id' => $extractedId,
        ];
    }

    public function generateOtp($serialNumber = null, $model)
    {
        $requestData = null;

        if ($serialNumber) {
            $requestData = OtpRequest::where('serial_number', $serialNumber)
                ->where('model_type', config("ws-login-hook.supported_models.$model"))->first();

            if ($requestData) {
                $requestData->updated_at = Carbon::now();
                $requestData->save();
            }
        }

        if (! $requestData) {
            $requestData = OtpRequest::create([
                'serial_number' => $serialNumber ?? encrypt(uniqid()),
                'locale' => app()->getLocale(),
                'model_type' => config("ws-login-hook.supported_models.$model"),
            ]);
        }

        $requestData->otp = $this->getOtp();
        $requestData->save();

        return $this->buildOtpPayload($requestData);
    }

    public function buildOtpPayload(OtpRequest $requestData): array
    {
        $encryptedOtp = $this->enctyptOtp($requestData->id, $requestData->otp);

        return [
            'request_id' => $requestData->id,
            'is_expired' => $requestData->is_expired,
            'expires_at' => $requestData->expir_at->toIso8601String(),
            'serial_number' => $requestData->serial_number,
            'channel' => self::otpChannelName($requestData->serial_number),
            'otp' => $encryptedOtp,
            'url' => $this->generateWhatsappUrl($encryptedOtp),
        ];
    }

    public static function otpChannelName(string $serialNumber): string
    {
        return 'otp.'.sha1($serialNumber);
    }

    public function handleWsWebhook(Request $request): ?array
    {
        if ($request->event !== 'message.received') {

            return null;
        }

        $value = $request->data['data']['value'];
        $message = $value['messages'][0] ?? null;

        if (! $message || ($message['type'] ?? null) !== 'text') {
            \Log::channel('info')->info('WS Webhook message not found');
            return null;
        }

        $contact = $value['contacts'][0] ?? null;

        $parsed = [
            'message' => $message['text']['body'] ?? null,
            'phone_number' => $message['from'] ?? null,
            'profile_name' => $contact['profile']['name'] ?? null,
        ];

        return $parsed;
    }

    public function verifyOtp($otp)
    {
        $decryptedOtp = $this->decryptOtp($otp);
        if (! $decryptedOtp) {
            return false;
        }

        $request = OtpRequest::where($decryptedOtp)->first();
        if (! $request) {
            return false;
        }

        $request->status = 'verified';
        $request->save();

        return $request;
    }

    public function getMessage($locale = 'ar')
    {
        $messages = __("Login successful", locale: $locale)." 👍🏻 ".__("Please follow the instructions inside the app", locale: $locale);
        return $messages;
    }

    public function getRequestStatus($requestId, $serialNumber)
    {
        $request = OtpRequest::where('serial_number', $serialNumber)->find($requestId);
        if (! $request) {
            return false;
        }

        return $request;
    }

    public function generateWhatsappUrl($otp)
    {
        $reciverNumber = preg_replace('/\D/', '', config('ws-login-hook.whatsapp_reciver_number'));
        $message = __("Send Message Without Modification", locale: locale());
        $message .= " ($otp)";

        return 'https://wa.me/'.$reciverNumber.'?text='.rawurlencode($message);
    }
    static function sendWsMessage($message, $phone, $otpRequest, $parsed)
    {
        try {

            $client = new Client();
            $body = ['phone' => $phone, 'message' => $message];
            logger('sendWsMessage body', [$body]);
            $headers = [
                'Authorization' => 'Bearer '.config('ws-login-hook.ws_api_token'),
                'Content-Type' => 'application/json',
            ];
            $request = new GuzzleRequest(
                'POST',
                config('ws-login-hook.whatsapp_base_url').'/api/send',
                $headers,
                json_encode($body)
            );

            $res = $client->sendAsync($request)->wait();
            return json_decode($res->getBody(), true);

        } catch (\Exception $e) {
            logger('sendWsMessage error', [$e->getMessage()]);
            return ["Result" => "false", "Message" => $e->getMessage()];
        }
    }

    /**
     * Sends a template that Meta approved: the only message a customer gets when they did not write in the last 24 hours.
     *
     * @param array $parameters the values of {{1}}, {{2}}, ... of the body, in order
     * @return array Result: "true", "false" (refused, it can be sent again), or "unknown" (no clear answer: it may have been
     *               delivered, so do not send it again)
     */
    static function sendTemplate($phone, $name, $language, array $parameters = [])
    {
        $body = ['phone' => $phone, 'template' => ['name' => $name, 'language' => ['code' => $language]]];
        if ($parameters) {
            $body['template']['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn ($value) => ['type' => 'text', 'text' => self::templateText($value)], array_values($parameters)),
            ]];
        }

        try {
            $response = Http::withToken((string) config('ws-login-hook.ws_api_token'))
                ->acceptJson()
                ->timeout(20)
                ->post(rtrim((string) config('ws-login-hook.whatsapp_base_url'), '/').'/api/send/template', $body);
        } catch (ConnectionException $e) {
            // 28 = timeout, the request may have arrived
            $unknown = str_contains($e->getMessage(), 'cURL error 28');

            return ['Result' => $unknown ? 'unknown' : 'false', 'Message' => $e->getMessage()];
        }

        if ($response->serverError()) {
            return ['Result' => 'unknown', 'Message' => 'HTTP '.$response->status()];
        }

        // HTTP 200 with data.success = false when Meta refuses it
        if ($response->failed() || $response->json('data.success') !== true) {
            return ['Result' => 'false', 'Message' => 'HTTP '.$response->status().' '.$response->body()];
        }

        return ['Result' => 'true', 'data' => $response->json('data')];
    }

    /** Meta refuses an empty value, new lines, tabs and more than 4 spaces. */
    private static function templateText($value): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $text === '' ? '-' : $text;
    }

    public function validatePhoneNumber($phone_number, $country_code = '')
    {
        $defaultCountryCode = '965';
        $invalidResponse = function ($countryCode, $nationalNumber) use ($defaultCountryCode) {
            return [
                'success' => false,
                'country_code' => $countryCode !== '' ? '+'.ltrim($countryCode, '+') : "+$defaultCountryCode",
                'national_number' => $nationalNumber,
                'error' => __('apps::frontend.general.phone_not_valid'),
            ];
        };

        if ($phone_number === null || $phone_number === '') {
            return $invalidResponse($country_code, $phone_number);
        }

        $phone_number = $this->convertArabicIndicDigitsToWesternDigits((string) $phone_number);
        $country_code = $this->convertArabicIndicDigitsToWesternDigits((string) $country_code);
        $country_code = ltrim($country_code, '+');
        $phone_number = preg_replace('/[\s\-()]/', '', $phone_number);

        if ($country_code !== '') {
            $nationalNumber = ltrim($phone_number, '+');
            if (str_starts_with($nationalNumber, $country_code)) {
                $nationalNumber = substr($nationalNumber, strlen($country_code));
            }
            $fullMobileNumber = '+'.$country_code.$nationalNumber;
        } else {
            $fullMobileNumber = $this->handleMobileValidation($phone_number);
        }

        if ($fullMobileNumber === null || $fullMobileNumber === '' || ! preg_match('/\+\d+/', $fullMobileNumber)) {
            return $invalidResponse($country_code, $phone_number);
        }

        try {
            $phoneUtil = \libphonenumber\PhoneNumberUtil::getInstance();
            $phoneNumber = $phoneUtil->parse($fullMobileNumber, null);
            $isValid = $phoneUtil->isValidNumber($phoneNumber);
            $phoneNumberFormated = $phoneUtil->format($phoneNumber, \libphonenumber\PhoneNumberFormat::E164);

            if ($isValid) {
                $nationalNumber = $phoneNumber->getNationalNumber();
                $parsedCountryCode = $phoneNumber->getCountryCode();

                return [
                    'success' => true,
                    'phone_number' => $phoneNumberFormated,
                    'national_number' => $nationalNumber,
                    'country_code' => "+$parsedCountryCode",
                    'phone_object' => $phoneNumber,
                ];
            }

            return $invalidResponse($country_code, $phone_number);
        } catch (\libphonenumber\NumberParseException $e) {
            return $invalidResponse($country_code, $phone_number);
        }
    }

    public function convertArabicIndicDigitsToWesternDigits($number)
    {
        return preg_replace_callback('/[٠-٩]/u', function ($match) {
            $arabicNums = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
            return array_search($match[0], $arabicNums);
        }, $number);
    }

    public function handleMobileValidation($mobile)
    {
        if (! empty($mobile) && preg_match('/^\d{8}$/', $mobile)) {
            return '+965'.$mobile;
        }
        if (! empty($mobile) && strpos($mobile, '+') !== 0) {
            return '+'.ltrim($mobile, '+');
        }
        return $mobile;
    }
}
