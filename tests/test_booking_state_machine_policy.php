<?php
require_once __DIR__ . '/../includes/classes/BookingStateMachine.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    ++$checks;
    echo "PASS: $message\n";
};

$check(BookingStateMachine::canTransition('pending', 'accepted'), 'pending can transition to accepted');
$check(BookingStateMachine::canTransition('pending', 'declined'), 'pending can transition to declined');
$check(!BookingStateMachine::canTransition('pending', 'completed'), 'pending cannot skip directly to completed');
$check(!BookingStateMachine::canTransition('accepted', 'on_the_way'), 'on_the_way is not introduced as a booking status');
$check(BookingStateMachine::canTransition('accepted', 'arrived'), 'accepted can transition to confirmed arrival');
$check(BookingStateMachine::canTransition('arrived', 'in_progress'), 'work requires confirmed arrival');
$check(BookingStateMachine::canTransition('in_progress', 'completed'), 'in-progress work can transition to completed');
$check(BookingStateMachine::allows('accept', 'pending', 'worker'), 'assigned worker action policy accepts pending requests');
$check(!BookingStateMachine::allows('accept', 'pending', 'customer'), 'customer cannot accept a worker booking');
$check(!BookingStateMachine::allows('complete', 'pending', 'worker'), 'worker cannot complete a pending booking');
$check(BookingStateMachine::allows('mark_arrived', 'accepted', 'worker'), 'worker can report arrival for accepted booking');
$check(!BookingStateMachine::allows('mark_arrived', 'accepted', 'customer'), 'customer cannot report worker arrival');
$check(BookingStateMachine::allows('approve_manual_arrival', 'accepted', 'customer'), 'customer can approve manual arrival for an accepted booking');
$check(BookingStateMachine::allows('approve_manual_arrival', 'arrived', 'customer'), 'customer can confirm a manual arrival recovery without changing status');
$check(!BookingStateMachine::allows('approve_manual_arrival', 'accepted', 'worker'), 'worker cannot approve their own manual arrival');
$check(BookingStateMachine::allows('complete', 'in_progress', 'worker'), 'worker can submit completion from in-progress state');
$check(BookingStateMachine::allows('complete', 'in_progress', 'admin'), 'admin completion compatibility is preserved');
$check(!BookingStateMachine::allows('complete', 'in_progress', 'customer'), 'customer cannot complete on behalf of worker');
$check(BookingStateMachine::allows('start_travel', 'accepted', 'worker'), 'authorized travel action retains accepted booking state');
$check(BookingStateMachine::allows('reject', 'pending', 'worker'), 'legacy reject request alias remains supported');

echo "All $checks booking state-machine policy checks passed.\n";
