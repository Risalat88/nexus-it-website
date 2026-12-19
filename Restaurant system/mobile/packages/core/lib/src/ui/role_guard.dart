import 'package:flutter/material.dart';

import '../auth/session.dart';

/// Shows [child] only to a signed-in user whose role is in [allowed]; otherwise [signIn] or a refusal.
class RoleGuard extends StatelessWidget {
  const RoleGuard({super.key, required this.session, required this.allowed, required this.signIn, required this.child});

  final SessionController session;
  final Set<AppRole> allowed;
  final Widget signIn;
  final Widget child;

  @override
  Widget build(BuildContext context) => ValueListenableBuilder<Session?>(
        valueListenable: session,
        builder: (context, s, _) {
          if (s == null) return signIn;
          if (allowed.contains(s.role)) return child;
          return Scaffold(
            body: Center(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Column(mainAxisSize: MainAxisSize.min, children: [
                  Text('This app is not for ${s.role.name} accounts.', textAlign: TextAlign.center),
                  const SizedBox(height: 16),
                  FilledButton(onPressed: session.signOut, child: const Text('Sign out')),
                ]),
              ),
            ),
          );
        },
      );
}
