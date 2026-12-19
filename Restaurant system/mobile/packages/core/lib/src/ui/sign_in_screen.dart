import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../api/api_client.dart';
import '../auth/session.dart';

/// Phone + SMS code, against `POST auth/otp` and `auth/otp/verify`.
class SignInScreen extends StatefulWidget {
  const SignInScreen({super.key, required this.api, required this.session, required this.title});

  final ApiClient api;
  final SessionController session;
  final String title;

  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> {
  final _phone = TextEditingController();
  final _code = TextEditingController();
  bool _sent = false;
  bool _busy = false;
  String? _error;

  Future<void> _run(Future<void> Function() action) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action();
    } on ApiException catch (e) {
      _error = e.message;
    } on ApiOffline {
      _error = 'No connection. Try again.';
    }
    if (mounted) setState(() => _busy = false);
  }

  Future<void> _send() => _run(() async {
        await widget.api.post('auth/otp', {'phone': _phone.text.trim()});
        _sent = true;
      });

  Future<void> _verify() => _run(() async {
        final res = await widget.api.post('auth/otp/verify', {'phone': _phone.text.trim(), 'code': _code.text.trim()});
        final user = res['user'] as Map<String, dynamic>;
        await widget.session.signIn(Session(
          token: res['token'] as String,
          userId: user['id'] as int,
          role: AppRole.values.byName(user['role'] as String? ?? 'customer'),
          name: user['name'] as String?,
          phone: user['phone'] as String?,
        ));
      });

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final submit = _busy ? null : (_sent ? _verify : _send);
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 420),
            child: ListView(shrinkWrap: true, padding: const EdgeInsets.all(24), children: [
              Align(
                alignment: Alignment.centerLeft,
                child: Container(
                  width: 56,
                  height: 56,
                  decoration: BoxDecoration(color: t.colorScheme.primary, borderRadius: BorderRadius.circular(16)),
                  alignment: Alignment.center,
                  child: Text(widget.title.substring(0, 1), style: t.textTheme.headlineSmall?.copyWith(color: t.colorScheme.onPrimary, fontWeight: FontWeight.w800)),
                ),
              ),
              const SizedBox(height: 24),
              Text(widget.title, style: t.textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w800)),
              const SizedBox(height: 6),
              Text(_sent ? 'Enter the 6-digit code we sent to ${_phone.text.trim()}.' : 'Sign in with your mobile number. We text you a code — no password.',
                  style: t.textTheme.bodyLarge?.copyWith(color: t.colorScheme.onSurfaceVariant)),
              const SizedBox(height: 28),
              if (!_sent)
                TextField(
                  controller: _phone,
                  autofocus: true,
                  keyboardType: TextInputType.phone,
                  autofillHints: const [AutofillHints.telephoneNumber],
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(11)],
                  textInputAction: TextInputAction.done,
                  onSubmitted: (_) => submit?.call(),
                  style: t.textTheme.titleLarge,
                  decoration: const InputDecoration(labelText: 'Mobile number', hintText: '01XXXXXXXXX', prefixIcon: Icon(Icons.phone_iphone)),
                )
              else
                TextField(
                  controller: _code,
                  autofocus: true,
                  keyboardType: TextInputType.number,
                  autofillHints: const [AutofillHints.oneTimeCode],
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                  maxLength: 6,
                  textAlign: TextAlign.center,
                  onSubmitted: (_) => submit?.call(),
                  style: t.textTheme.headlineSmall?.copyWith(letterSpacing: 12, fontWeight: FontWeight.w700),
                  decoration: const InputDecoration(labelText: '6-digit code', counterText: ''),
                ),
              if (_error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(_error!, style: TextStyle(color: t.colorScheme.error)),
                ),
              const SizedBox(height: 20),
              FilledButton(
                onPressed: submit,
                child: _busy
                    ? SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: t.colorScheme.onPrimary))
                    : Text(_sent ? 'Verify' : 'Send code'),
              ),
              if (_sent)
                TextButton(
                  onPressed: _busy ? null : () => setState(() {
                    _sent = false;
                    _code.clear();
                    _error = null;
                  }),
                  child: const Text('Change number'),
                ),
            ]),
          ),
        ),
      ),
    );
  }
}

/// Email/phone + password for staff apps, against `POST auth/staff/login` (managers and kitchen cannot use SMS codes).
class StaffSignInScreen extends StatefulWidget {
  const StaffSignInScreen({super.key, required this.api, required this.session, required this.title});

  final ApiClient api;
  final SessionController session;
  final String title;

  @override
  State<StaffSignInScreen> createState() => _StaffSignInScreenState();
}

class _StaffSignInScreenState extends State<StaffSignInScreen> {
  final _login = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  bool _show = false;
  String? _error;

  Future<void> _submit() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final res = await widget.api.post('auth/staff/login', {'login': _login.text.trim(), 'password': _password.text, 'device': 'phone'});
      final user = res['user'] as Map<String, dynamic>;
      await widget.session.signIn(Session(
        token: res['token'] as String,
        userId: user['id'] as int,
        role: AppRole.values.byName(user['role'] as String),
        name: user['name'] as String?,
        phone: user['phone'] as String?,
      ));
    } on ApiException catch (e) {
      _error = e.status == 404 ? 'This restaurant uses the Restaurant PC. Sign in there.' : e.message;
    } on ApiOffline {
      _error = 'No connection. Try again.';
    }
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 420),
            child: AutofillGroup(
              child: ListView(shrinkWrap: true, padding: const EdgeInsets.all(24), children: [
                Align(
                  alignment: Alignment.centerLeft,
                  child: Container(
                    width: 56,
                    height: 56,
                    decoration: BoxDecoration(color: t.colorScheme.primary, borderRadius: BorderRadius.circular(16)),
                    alignment: Alignment.center,
                    child: Icon(Icons.storefront, color: t.colorScheme.onPrimary, size: 28),
                  ),
                ),
                const SizedBox(height: 24),
                Text(widget.title, style: t.textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w800)),
                const SizedBox(height: 6),
                Text('Sign in with your staff email or phone and password.', style: t.textTheme.bodyLarge?.copyWith(color: t.colorScheme.onSurfaceVariant)),
                const SizedBox(height: 28),
                TextField(
                  controller: _login,
                  autofocus: true,
                  keyboardType: TextInputType.emailAddress,
                  autofillHints: const [AutofillHints.username],
                  textInputAction: TextInputAction.next,
                  decoration: const InputDecoration(labelText: 'Email or phone', prefixIcon: Icon(Icons.person_outline)),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: _password,
                  obscureText: !_show,
                  autofillHints: const [AutofillHints.password],
                  onSubmitted: (_) => _busy ? null : _submit(),
                  decoration: InputDecoration(
                    labelText: 'Password',
                    prefixIcon: const Icon(Icons.lock_outline),
                    suffixIcon: IconButton(
                      tooltip: _show ? 'Hide password' : 'Show password',
                      icon: Icon(_show ? Icons.visibility_off : Icons.visibility),
                      onPressed: () => setState(() => _show = !_show),
                    ),
                  ),
                ),
                if (_error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_error!, style: TextStyle(color: t.colorScheme.error))),
                const SizedBox(height: 20),
                FilledButton(
                  onPressed: _busy ? null : _submit,
                  child: _busy
                      ? SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: t.colorScheme.onPrimary))
                      : const Text('Sign in'),
                ),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}
