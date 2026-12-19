import 'package:flutter/material.dart';

/// Matches the server's `stock_alarms.tier` (amber, red) plus info/ok for local notices.
enum AlarmLevel {
  ok(Color(0xFF15803D), Icons.check_circle),
  info(Color(0xFF1D4ED8), Icons.info),
  amber(Color(0xFFB45309), Icons.warning_amber),
  red(Color(0xFFB91C1C), Icons.error);

  const AlarmLevel(this.color, this.icon);

  final Color color;
  final IconData icon;

  static AlarmLevel fromTier(String? tier) => switch (tier) {
        'red' => red,
        'amber' => amber,
        _ => info,
      };
}

class AlarmBanner extends StatelessWidget {
  const AlarmBanner({super.key, required this.level, required this.message, this.action, this.onAction});

  final AlarmLevel level;
  final String message;
  final String? action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => Semantics(
        liveRegion: true,
        child: Material(
          color: level.color,
          child: SafeArea(
            bottom: false,
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
              child: Row(children: [
                Icon(level.icon, color: Colors.white),
                const SizedBox(width: 12),
                Expanded(child: Text(message, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600))),
                if (action != null) TextButton(onPressed: onAction, style: TextButton.styleFrom(foregroundColor: Colors.white), child: Text(action!)),
              ]),
            ),
          ),
        ),
      );

  /// Pins the banner above the current screen until dismissed or replaced; red alarms stay until acted on.
  static void show(BuildContext context, AlarmLevel level, String message, {String? action, VoidCallback? onAction}) {
    final messenger = ScaffoldMessenger.of(context)..hideCurrentMaterialBanner();
    messenger.showMaterialBanner(MaterialBanner(
      backgroundColor: level.color,
      leading: Icon(level.icon, color: Colors.white),
      content: Text(message, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600)),
      actions: [
        TextButton(
          onPressed: () {
            messenger.hideCurrentMaterialBanner();
            onAction?.call();
          },
          style: TextButton.styleFrom(foregroundColor: Colors.white),
          child: Text(action ?? 'Dismiss'),
        ),
      ],
    ));
  }
}
