import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import 'customer_scope.dart';
import 'screens/home_screen.dart';

/// Customer flavor: signed-in customers land on the home toggle; everyone else signs in by phone.
class CustomerApp extends StatelessWidget {
  const CustomerApp({super.key, required this.api, required this.store, required this.session, required this.manifest, required this.basket, required this.addresses});

  final ApiClient api;
  final LocalStore store;
  final SessionController session;
  final ManifestRepository manifest;
  final Basket basket;
  final AddressBook addresses;

  static Future<CustomerApp> create({required ApiClient api, required LocalStore store, required SessionController session}) async {
    final basket = Basket(store);
    final addresses = AddressBook(store);
    await Future.wait([basket.load(), addresses.load()]);
    return CustomerApp(api: api, store: store, session: session, manifest: ManifestRepository(api, store), basket: basket, addresses: addresses);
  }

  @override
  Widget build(BuildContext context) => CustomerScope(
        api: api,
        store: store,
        session: session,
        manifest: manifest,
        basket: basket,
        addresses: addresses,
        child: MaterialApp(
          title: 'Nexis',
          theme: nexisTheme(Brightness.light),
          darkTheme: nexisTheme(Brightness.dark),
          home: RoleGuard(
            session: session,
            allowed: const {AppRole.customer},
            signIn: SignInScreen(api: api, session: session, title: 'Nexis'),
            child: const HomeScreen(),
          ),
        ),
      );
}
