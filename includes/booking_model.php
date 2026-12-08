<?php
/** Fail closed before any legacy lifecycle mutation of staged quotation bookings. */
function assertLegacyBookingModel(array $booking):void {
    if(($booking['booking_model']??'legacy_hourly')!=='legacy_hourly')throw new DomainException('Specific-service requests cannot use legacy booking actions.',409);
}
