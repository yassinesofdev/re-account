<x-mail::message>
# Your email was changed

Hi {{ $user->name }},

The email address on your RE-Account was changed from **{{ $oldEmail }}** to **{{ $newEmail }}**.

If you made this change, there's nothing to do. If you didn't, reset your password and contact support right away.

Thanks,<br>
RE-Account
</x-mail::message>
