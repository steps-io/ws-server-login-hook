<?php

namespace Steps\WsLoginHook\Services;

use Steps\WsLoginHook\Models\OtpRequest;
use Illuminate\Http\Request;

interface WhatsappAuthHandlerInterface
{
    private function getOtp();

    public function enctyptOtp($id, $otp);

    public function decryptOtp($otp);

    public function generateOtp($serialNumber = null, $model);

    private function buildOtpPayload(OtpRequest $requestData): array;

    public static function otpChannelName(string $serialNumber): string;

    public function handleWsWebhook(Request $request): ?array;

    public function verifyOtp($otp);

    public function getMessage($locale = 'ar');

    public function getRequestStatus($requestId, $serialNumber);

    private function generateWhatsappUrl($otp);

    static function sendWsMessage($message, $phone);

    public function validatePhoneNumber($phone_number, $country_code = '');

    public function convertArabicIndicDigitsToWesternDigits($number);

    public function handleMobileValidation($mobile);
}
