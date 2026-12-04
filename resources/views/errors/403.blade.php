@extends('errors.zen')

@section('title', 'No access')
@section('code', '403')
@section('headline')
This one is <em>not yours</em> to open.
@endsection
@section('message', 'Your account does not have access to this page. If you think it should, ask the owner of the workspace to change your role.')
