import 'package:nexis_core/nexis_core.dart';

/// Same role sets as the server's `role:` route middleware.
enum Flavor {
  customer('Nexis', {AppRole.customer}),
  rider('Nexis Rider', {AppRole.rider}),
  manager('Nexis Manager', {AppRole.manager, AppRole.owner}),
  kitchen('Nexis Kitchen', {AppRole.kitchen, AppRole.manager, AppRole.owner});

  const Flavor(this.title, this.roles);

  final String title;
  final Set<AppRole> roles;
}
