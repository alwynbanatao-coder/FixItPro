<?php

class WorkerRecommendationRanker {
    /** A date classifies ranking only; callers must first enforce appointment eligibility. */
    public static function isFutureAppointment(string $requestedDate, ?int $now = null): bool {
        $today = (new DateTimeImmutable('@'.($now ?? time())))
            ->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d');
        return $requestedDate !== '' && $requestedDate > $today;
    }

    public static function score(
        float $averageRating,
        int $reviewCount,
        float $distanceKm,
        bool $isOnline,
        bool $isBusy,
        float $ratingWeight,
        float $proximityWeight,
        float $availabilityWeight,
        float $bayesianM,
        float $bayesianPrior,
        float $cityCoverageKm,
        bool $isFutureAppointment = false
    ): array {
        $bayesianRating = (($reviewCount * $averageRating) + ($bayesianM * $bayesianPrior))
            / ($reviewCount + $bayesianM);
        $ratingScore = min(1.0, max(0.0, $bayesianRating / 5.0));
        $proximityScore = 1.0 - min($distanceKm / $cityCoverageKm, 1.0);
        $availabilityScore = $isFutureAppointment ? 1.0 : (($isOnline && !$isBusy) ? 1.0 : ($isOnline ? 0.3 : 0.0));
        $finalScore = ($ratingScore * $ratingWeight)
            + ($proximityScore * $proximityWeight)
            + ($availabilityScore * $availabilityWeight);

        return [
            'bayesian_rating' => $bayesianRating,
            'rating_score' => $ratingScore,
            'proximity_score' => $proximityScore,
            'availability_score' => $availabilityScore,
            'final_score' => $finalScore,
        ];
    }

    public static function sort(array &$workers, string $sortMode): void {
        match ($sortMode) {
            'rating' => usort($workers, static fn($a, $b) => ($b['bayesian_rating'] <=> $a['bayesian_rating'])
                ?: ($b['review_count'] <=> $a['review_count']) ?: ((int)$a['id'] <=> (int)$b['id'])),
            'distance' => usort($workers, static fn($a, $b) => ($a['distance_km'] <=> $b['distance_km'])
                ?: ((int)$a['id'] <=> (int)$b['id'])),
            'price_low' => usort($workers, static fn($a, $b) => ((float)$a['hourly_rate'] <=> (float)$b['hourly_rate'])
                ?: ($b['score'] <=> $a['score']) ?: ((int)$a['id'] <=> (int)$b['id'])),
            'price_high' => usort($workers, static fn($a, $b) => ((float)$b['hourly_rate'] <=> (float)$a['hourly_rate'])
                ?: ($b['score'] <=> $a['score']) ?: ((int)$a['id'] <=> (int)$b['id'])),
            default => usort($workers, static fn($a, $b) => ($b['score'] <=> $a['score']) ?: ((int)$a['id'] <=> (int)$b['id'])),
        };
    }
}
