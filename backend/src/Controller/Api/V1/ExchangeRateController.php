<?php

namespace App\Controller\Api\V1;

use App\Http\SafeError;
use App\Service\ExchangeRateService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/exchange-rates')]
class ExchangeRateController extends AbstractController
{
    public function __construct(
        private readonly ExchangeRateService $exchangeRateService,
    ) {}

    /**
     * Get all BNR exchange rates: the latest ones, or with ?date=YYYY-MM-DD the ones an invoice
     * with that tax date uses (the last published before it).
     */
    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $date = (string) $request->query->get('date', '');
        $day = null;
        if ($date !== '') {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($day === false || $day->format('Y-m-d') !== $date) {
                return $this->json(['error' => 'date must be YYYY-MM-DD.'], Response::HTTP_BAD_REQUEST);
            }
        }

        try {
            $data = $day !== null ? $this->exchangeRateService->getRatesValidOn($day) : $this->exchangeRateService->getRates();
            if ($data === null) {
                return $this->json(['error' => 'No exchange rates available for this date.'], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            // Flatten for easier consumption: { EUR: 4.9750, USD: 4.5600, ... }
            $flat = [];
            foreach ($data['rates'] as $currency => $info) {
                $flat[$currency] = round($info['value'] / $info['multiplier'], 4);
            }

            return $this->json([
                'date' => $data['date'],
                'base' => 'RON',
                'rates' => $flat,
            ]);
        } catch (\Throwable $e) {
            return $this->json(['error' => SafeError::message($e)], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Convert an amount between currencies.
     * Query params: amount, from, to
     */
    #[Route('/convert', methods: ['GET'])]
    public function convert(Request $request): JsonResponse
    {
        $amount = (float) $request->query->get('amount', '0');
        $from = strtoupper($request->query->get('from', 'EUR'));
        $to = strtoupper($request->query->get('to', 'RON'));

        if ($amount <= 0) {
            return $this->json(['error' => 'Amount must be positive.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->exchangeRateService->convert($amount, $from, $to);

            return $this->json($result);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => SafeError::message($e)], Response::HTTP_BAD_REQUEST);
        }
    }
}
