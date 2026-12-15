@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/brand/mrclock.png" class="logo" alt="Mr. Clock" width="180" style="width: 180px; max-width: 180px; height: auto;">
</a>
</td>
</tr>
