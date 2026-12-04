@extends('errors.zen')

@section('title', 'Too many requests')
@section('code', '429')
@section('headline')
A little <em>too fast.</em>
@endsection
@section('message', 'You sent a lot of requests in a short time. Wait a minute, then try again.')
