@extends('errors.zen')

@section('title', 'Something went wrong')
@section('code', '500')
@section('headline')
Something <em>broke</em> on our side.
@endsection
@section('message', 'It is not something you did. The error has been recorded. Try again in a moment.')
