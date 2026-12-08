<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');

switch ($path) {
    case '/full':
        echo json_encode(['address' => [
            'house_number' => '12',
            'road' => 'Synthetic Test Road',
            'purok' => 'Purok 4',
            'suburb' => 'Barangay 1',
            'city' => 'Bacolod City',
            'country' => 'Philippines',
            'unexpected' => 'must not be returned',
        ]]);
        break;

    case '/missing':
        echo json_encode(['address' => ['city' => 'Bacolod', 'country' => 'Philippines']]);
        break;

    case '/wrong-city':
        echo json_encode(['address' => ['city' => 'Silay City', 'road' => 'Synthetic Road']]);
        break;

    case '/bad-json':
        echo '{invalid';
        break;

    case '/provider-error':
        http_response_code(503);
        echo json_encode(['error' => 'synthetic provider failure']);
        break;

    case '/redirect':
        http_response_code(302);
        header('Location: https://8.8.8.8/public-fallback');
        break;

    default:
        http_response_code(404);
        echo json_encode(['error' => 'not found']);
}
