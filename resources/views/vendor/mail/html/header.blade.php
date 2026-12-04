@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">{!! $slot !!}</a>
<table class="brand-bar" align="center" width="56" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="brand-bar-fill" height="4"></td>
</tr>
</table>
</td>
</tr>
