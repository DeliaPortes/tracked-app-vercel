import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../data/tracked_api_client.dart';
import '../services/push_notification_service.dart';

class AuthState extends ChangeNotifier {
  AuthState({
    required this.api,
    this.pushNotifications,
    FlutterSecureStorage? storage,
    bool restoreOnStart = true,
  }) : _storage = storage ?? const FlutterSecureStorage(),
       isRestoring = restoreOnStart;

  static const _tokenKey = 'tracked_access_token';

  final TrackedApiClient api;
  final PushNotificationService? pushNotifications;
  final FlutterSecureStorage _storage;

  Map<String, dynamic>? user;
  bool isRestoring;
  String? restoreError;

  Future<void> restoreSession() async {
    if (!isRestoring) return;

    try {
      final token = await _storage.read(key: _tokenKey);
      if (token == null || token.isEmpty) return;

      api.setToken(token);
      final response = await api.get('/me');
      if (response is! Map<String, dynamic> || !_validRole(response['role'])) {
        throw const ApiException('The saved account has an invalid role.');
      }

      user = response;
      await pushNotifications?.registerDevice(api);
    } on ApiException catch (error) {
      if (error.statusCode == 401) {
        await _clearSavedSession();
      } else {
        restoreError = error.message;
      }
    } catch (error) {
      debugPrint('TrackEd session restore failed: $error');
      restoreError = 'Could not restore the saved session. Please try again.';
    } finally {
      isRestoring = false;
      notifyListeners();
    }
  }

  Future<void> retryRestore() async {
    isRestoring = true;
    restoreError = null;
    notifyListeners();
    await restoreSession();
  }

  Future<void> login(String email, String password) async {
    final response = await api.post(
      '/auth/login',
      body: {'email': email.trim(), 'password': password},
    );
    if (response is! Map<String, dynamic> ||
        response['token'] is! String ||
        response['user'] is! Map<String, dynamic>) {
      throw const ApiException(
        'TrackEd API returned an invalid login response.',
      );
    }

    final token = response['token'] as String;
    final account = Map<String, dynamic>.from(response['user'] as Map);
    if (!_validRole(account['role'])) {
      throw const ApiException('This account has an invalid role.');
    }

    api.setToken(token);
    try {
      await _storage.write(key: _tokenKey, value: token);
    } catch (error) {
      api.setToken(null);
      debugPrint('TrackEd could not securely store the access token: $error');
      throw const ApiException(
        'Could not securely save your session on this device.',
      );
    }

    user = account;
    restoreError = null;
    notifyListeners();
    await pushNotifications?.registerDevice(api);
  }

  Future<void> logout() async {
    ApiException? logoutError;
    await pushNotifications?.unregisterDevice(api);

    try {
      await api.post('/auth/logout');
    } on ApiException catch (error) {
      logoutError = error;
    } finally {
      await _clearSavedSession();
      user = null;
      notifyListeners();
    }

    if (logoutError != null) throw logoutError;
  }

  Future<void> _clearSavedSession() async {
    api.setToken(null);
    await _storage.delete(key: _tokenKey);
  }

  bool _validRole(Object? role) =>
      role == 'admin' || role == 'teacher' || role == 'parent';
}
