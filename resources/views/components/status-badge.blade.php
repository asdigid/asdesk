@props(['status', 'text' => null, 'tone' => null])

@include('status-badge', ['status' => $status, 'badgeText' => $text, 'tone' => $tone])
