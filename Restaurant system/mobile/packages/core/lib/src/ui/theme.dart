import 'package:flutter/material.dart';
import 'package:flutter/cupertino.dart' show CupertinoPageTransitionsBuilder;

const nexisEmber = Color(0xFFD6500F);
const nexisInk = Color(0xFF1F1A15);
const nexisPaper = Color(0xFFF8F3EA);
const nexisTurmeric = Color(0xFFF4B63F);

const _body = 'packages/nexis_core/Figtree';
const _display = 'packages/nexis_core/Bricolage';

/// One look for every Nexis app; pass both to MaterialApp so the phone's dark mode is followed.
ThemeData nexisTheme(Brightness brightness) {
  final light = brightness == Brightness.light;
  final scheme = ColorScheme.fromSeed(seedColor: nexisEmber, brightness: brightness, dynamicSchemeVariant: DynamicSchemeVariant.fidelity).copyWith(
    primary: light ? nexisEmber : const Color(0xFFF26A21),
    onPrimary: light ? Colors.white : nexisInk,
    primaryContainer: light ? const Color(0xFFFFE0CC) : const Color(0xFF7A2C08),
    onPrimaryContainer: light ? const Color(0xFF7A2C08) : const Color(0xFFFFE0CC),
    secondaryContainer: light ? const Color(0xFFEDE5D8) : const Color(0xFF3A3129),
    onSecondaryContainer: light ? nexisInk : nexisPaper,
    tertiary: nexisTurmeric,
    onTertiary: nexisInk,
    surface: light ? nexisPaper : nexisInk,
    onSurface: light ? nexisInk : nexisPaper,
    onSurfaceVariant: light ? const Color(0xFF6E6457) : const Color(0xFFB3A796),
    surfaceContainerLowest: light ? Colors.white : const Color(0xFF2B241D),
    surfaceContainerLow: light ? const Color(0xFFF3ECE0) : const Color(0xFF29221C),
    surfaceContainer: light ? const Color(0xFFEDE5D8) : const Color(0xFF2E2620),
    outlineVariant: light ? const Color(0xFFE3D9CA) : const Color(0xFF41372E),
  );
  TextStyle d(double size, FontWeight w) => TextStyle(fontFamily: _display, fontSize: size, fontWeight: w, letterSpacing: -.02 * size, height: 1.05);
  const b = TextStyle(fontFamily: _body);
  final text = TextTheme(
    displayLarge: d(57, FontWeight.w800), displayMedium: d(45, FontWeight.w800), displaySmall: d(36, FontWeight.w800),
    headlineLarge: d(32, FontWeight.w800), headlineMedium: d(28, FontWeight.w800), headlineSmall: d(24, FontWeight.w700),
    titleLarge: d(22, FontWeight.w700), titleMedium: b.copyWith(fontWeight: FontWeight.w700), titleSmall: b.copyWith(fontWeight: FontWeight.w600),
    bodyLarge: b, bodyMedium: b, bodySmall: b, labelLarge: b.copyWith(fontWeight: FontWeight.w600), labelMedium: b.copyWith(fontWeight: FontWeight.w600), labelSmall: b,
  );
  const pill = StadiumBorder();
  const pad = EdgeInsets.symmetric(horizontal: 22, vertical: 14);
  const label = TextStyle(fontFamily: _body, fontSize: 16, fontWeight: FontWeight.w700);
  return ThemeData(
    useMaterial3: true,
    colorScheme: scheme,
    textTheme: text,
    primaryTextTheme: text,
    scaffoldBackgroundColor: scheme.surface,
    pageTransitionsTheme: const PageTransitionsTheme(builders: {
      TargetPlatform.android: FadeForwardsPageTransitionsBuilder(),
      TargetPlatform.iOS: CupertinoPageTransitionsBuilder(),
    }),
    appBarTheme: AppBarTheme(centerTitle: false, backgroundColor: Colors.transparent, scrolledUnderElevation: 0, titleTextStyle: d(26, FontWeight.w800).copyWith(color: scheme.onSurface)),
    cardTheme: CardThemeData(elevation: 0, margin: EdgeInsets.zero, color: scheme.surfaceContainerLowest, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(24), side: BorderSide(color: scheme.outlineVariant))),
    filledButtonTheme: FilledButtonThemeData(style: FilledButton.styleFrom(shape: pill, padding: pad, minimumSize: const Size(64, 52), textStyle: label, animationDuration: const Duration(milliseconds: 240))),
    outlinedButtonTheme: OutlinedButtonThemeData(style: OutlinedButton.styleFrom(shape: pill, padding: pad, minimumSize: const Size(64, 52), textStyle: label, foregroundColor: scheme.onSurface, side: BorderSide(color: scheme.onSurface.withValues(alpha: .2)))),
    textButtonTheme: TextButtonThemeData(style: TextButton.styleFrom(shape: pill, textStyle: label.copyWith(fontSize: 15))),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: scheme.surfaceContainerLowest,
      contentPadding: const EdgeInsets.symmetric(horizontal: 18, vertical: 18),
      border: OutlineInputBorder(borderRadius: BorderRadius.circular(18)),
      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(18), borderSide: BorderSide(color: scheme.outlineVariant)),
      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(18), borderSide: BorderSide(color: scheme.primary, width: 2)),
    ),
    chipTheme: ChipThemeData(shape: const StadiumBorder(), side: BorderSide.none, backgroundColor: scheme.surfaceContainer, selectedColor: scheme.onSurface,
        labelStyle: const TextStyle(fontFamily: _body, fontWeight: FontWeight.w600), secondaryLabelStyle: TextStyle(fontFamily: _body, fontWeight: FontWeight.w700, color: scheme.surface),
        checkmarkColor: scheme.surface, showCheckmark: false),
    segmentedButtonTheme: SegmentedButtonThemeData(style: SegmentedButton.styleFrom(selectedBackgroundColor: scheme.onSurface, selectedForegroundColor: scheme.surface, side: BorderSide(color: scheme.outlineVariant))),
    navigationBarTheme: NavigationBarThemeData(height: 72, backgroundColor: scheme.surfaceContainerLowest, indicatorColor: scheme.primaryContainer,
        labelTextStyle: const WidgetStatePropertyAll(TextStyle(fontFamily: _body, fontSize: 12, fontWeight: FontWeight.w600))),
    switchTheme: const SwitchThemeData(trackOutlineColor: WidgetStatePropertyAll(Colors.transparent)),
    snackBarTheme: SnackBarThemeData(behavior: SnackBarBehavior.floating, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)), backgroundColor: light ? nexisInk : nexisPaper),
    bottomSheetTheme: BottomSheetThemeData(showDragHandle: true, backgroundColor: scheme.surface, shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(32)))),
    listTileTheme: ListTileThemeData(shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18))),
  );
}

/// Fades and lifts its child into place; `index` staggers items in a list. Skipped when the phone asks for less motion.
class Rise extends StatefulWidget {
  const Rise({super.key, required this.child, this.index = 0});

  final Widget child;
  final int index;

  @override
  State<Rise> createState() => _RiseState();
}

class _RiseState extends State<Rise> with SingleTickerProviderStateMixin {
  // The stagger is a leading pause inside one animation, so no timer outlives the widget.
  late final _delay = 45 * widget.index.clamp(0, 8);
  late final _c = AnimationController(vsync: this, duration: Duration(milliseconds: 480 + _delay))..forward();
  late final _a = CurvedAnimation(parent: _c, curve: Interval(_delay / (480 + _delay), 1, curve: Curves.easeOutCubic));

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (MediaQuery.disableAnimationsOf(context)) return widget.child;
    return FadeTransition(
      opacity: _a,
      child: SlideTransition(position: Tween(begin: const Offset(0, .08), end: Offset.zero).animate(_a), child: widget.child),
    );
  }
}

/// Wraps each widget in a staggered [Rise].
List<Widget> riseAll(List<Widget> children) => [for (final (i, w) in children.indexed) Rise(index: i, child: w)];

/// Icon, title and a line of help for an empty list or a failed load.
class EmptyState extends StatelessWidget {
  const EmptyState({super.key, required this.icon, required this.title, this.message, this.action});

  final IconData icon;
  final String title;
  final String? message;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return Center(
      child: Rise(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            TweenAnimationBuilder(
              tween: Tween(begin: .6, end: 1.0),
              duration: const Duration(milliseconds: 700),
              curve: Curves.elasticOut,
              builder: (_, s, child) => Transform.scale(scale: s, child: child),
              child: Icon(icon, size: 44, color: t.colorScheme.primary),
            ),
            const SizedBox(height: 14),
            Text(title, style: t.textTheme.titleLarge, textAlign: TextAlign.center),
            if (message != null) ...[const SizedBox(height: 6), Text(message!, style: t.textTheme.bodyMedium?.copyWith(color: t.colorScheme.onSurfaceVariant), textAlign: TextAlign.center)],
            if (action != null) ...[const SizedBox(height: 16), action!],
          ]),
        ),
      ),
    );
  }
}
