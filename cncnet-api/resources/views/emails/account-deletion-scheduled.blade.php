Hello,

<p>Your CnCNet Ladder account is scheduled for deletion on <strong>{{ $scheduledFor->copy()->utc()->format('Y-m-d H:i') }} UTC</strong>.</p>
<p>To cancel, log in at <a href="{{ url('/auth/login') }}">{{ url('/auth/login') }}</a> before then and press "Cancel deletion".</p>
<p>When the account is deleted, your email address, name, social profiles, avatar, settings and IP and client history are removed. Your games, points, ratings and achievements are kept under an anonymous name.</p>
