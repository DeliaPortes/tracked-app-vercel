import 'package:flutter/material.dart';

import '../data/tracked_api_client.dart';
import '../state/auth_state.dart';
import 'module_screen.dart';

const _features = <ModuleFeature>[
  ModuleFeature(
    title: 'Students',
    path: '/students',
    icon: Icons.people_alt_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Teachers',
    path: '/teachers',
    icon: Icons.co_present_outlined,
    roles: {'admin', 'teacher'},
  ),
  ModuleFeature(
    title: 'Parents',
    path: '/parents',
    icon: Icons.family_restroom_outlined,
    roles: {'admin', 'teacher'},
  ),
  ModuleFeature(
    title: 'Classes',
    path: '/classes',
    icon: Icons.class_outlined,
    roles: {'admin', 'teacher'},
  ),
  ModuleFeature(
    title: 'Grades',
    path: '/grades',
    icon: Icons.grade_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Attendance',
    path: '/attendance',
    icon: Icons.fact_check_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Assignments',
    path: '/assignments',
    icon: Icons.assignment_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Messages',
    path: '/messages',
    icon: Icons.forum_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Announcements',
    path: '/announcements',
    icon: Icons.campaign_outlined,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Notifications',
    path: '/notifications',
    icon: Icons.notifications_none,
    roles: {'admin', 'teacher', 'parent'},
  ),
  ModuleFeature(
    title: 'Pending teachers',
    path: '/pending-teachers',
    icon: Icons.person_add_alt_1_outlined,
    roles: {'admin'},
  ),
];

class MainScreen extends StatefulWidget {
  const MainScreen({required this.authState, super.key});

  final AuthState authState;

  @override
  State<MainScreen> createState() => _MainScreenState();
}

class _MainScreenState extends State<MainScreen> {
  int _selectedIndex = 0;

  String get _role => widget.authState.user?['role'] as String? ?? '';

  @override
  Widget build(BuildContext context) {
    final user = widget.authState.user!;
    final pages = <Widget>[
      DashboardScreen(
        api: widget.authState.api,
        name: user['name'] as String? ?? 'TrackEd user',
        role: _role,
      ),
      FeatureListScreen(
        api: widget.authState.api,
        role: _role,
        features: _features
            .where((feature) => feature.availableFor(_role))
            .toList(),
      ),
      FeatureListScreen(
        api: widget.authState.api,
        role: _role,
        features: _features
            .where((feature) => feature.title == 'Messages')
            .toList(),
      ),
      ProfileScreen(user: user, onLogout: widget.authState.logout),
    ];

    return Scaffold(
      appBar: AppBar(
        title: Row(
          children: [
            const Icon(Icons.school_rounded),
            const SizedBox(width: 10),
            Text(
              'TrackEd',
              style: Theme.of(
                context,
              ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Refresh',
            onPressed: () => setState(() {}),
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: SafeArea(child: pages[_selectedIndex]),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _selectedIndex,
        onDestinationSelected: (index) {
          setState(() => _selectedIndex = index);
        },
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.dashboard_outlined),
            selectedIcon: Icon(Icons.dashboard),
            label: 'Overview',
          ),
          NavigationDestination(
            icon: Icon(Icons.grid_view_outlined),
            selectedIcon: Icon(Icons.grid_view),
            label: 'School',
          ),
          NavigationDestination(
            icon: Icon(Icons.forum_outlined),
            selectedIcon: Icon(Icons.forum),
            label: 'Messages',
          ),
          NavigationDestination(
            icon: Icon(Icons.account_circle_outlined),
            selectedIcon: Icon(Icons.account_circle),
            label: 'Profile',
          ),
        ],
      ),
    );
  }
}

class DashboardScreen extends StatefulWidget {
  const DashboardScreen({
    required this.api,
    required this.name,
    required this.role,
    super.key,
  });

  final TrackedApiClient api;
  final String name;
  final String role;

  @override
  State<DashboardScreen> createState() => _DashboardScreenState();
}

class _DashboardScreenState extends State<DashboardScreen> {
  late Future<dynamic> _dashboard;

  @override
  void initState() {
    super.initState();
    _dashboard = widget.api.get('/dashboard');
  }

  void _refresh() {
    setState(() => _dashboard = widget.api.get('/dashboard'));
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () async {
        _refresh();
        await _dashboard;
      },
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              gradient: const LinearGradient(
                colors: [Color(0xFF2A76C9), Color(0xFF1856A8)],
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
              ),
              borderRadius: BorderRadius.circular(18),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Welcome, ${widget.name}',
                  style: Theme.of(context).textTheme.headlineSmall?.copyWith(
                    color: Colors.white,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 6),
                Text(
                  '${_roleLabel(widget.role)} dashboard',
                  style: const TextStyle(color: Colors.white70),
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),
          FutureBuilder<dynamic>(
            future: _dashboard,
            builder: (context, snapshot) {
              if (snapshot.connectionState == ConnectionState.waiting) {
                return const Padding(
                  padding: EdgeInsets.all(32),
                  child: Center(child: CircularProgressIndicator()),
                );
              }
              if (snapshot.hasError) {
                return _LoadError(
                  message: snapshot.error.toString(),
                  onRetry: _refresh,
                );
              }
              if (snapshot.data is! Map<String, dynamic>) {
                return const _EmptyMessage(
                  message: 'The dashboard returned no summary data.',
                );
              }
              return _DashboardData(
                data: snapshot.data as Map<String, dynamic>,
              );
            },
          ),
        ],
      ),
    );
  }
}

class _DashboardData extends StatelessWidget {
  const _DashboardData({required this.data});

  final Map<String, dynamic> data;

  @override
  Widget build(BuildContext context) {
    final children = data['children'];
    if (children is List) {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (data['unreadMessages'] != null)
            _SummaryTile(
              label: 'Unread messages',
              value: data['unreadMessages'].toString(),
              icon: Icons.mark_email_unread_outlined,
            ),
          const SizedBox(height: 12),
          if (children.isEmpty)
            const _EmptyMessage(message: 'No linked students were found.')
          else
            ...children.map((child) {
              if (child is! Map<String, dynamic>) {
                return const SizedBox.shrink();
              }
              return _ChildSummary(child: child);
            }),
        ],
      );
    }

    final summaries = data.entries
        .where((entry) => entry.value is num || entry.value is String)
        .toList();
    if (summaries.isEmpty) {
      return const _EmptyMessage(message: 'No dashboard summary is available.');
    }
    return LayoutBuilder(
      builder: (context, constraints) {
        final columns = constraints.maxWidth > 640 ? 3 : 2;
        final tileWidth = (constraints.maxWidth - 12 * (columns - 1)) / columns;
        return Wrap(
          spacing: 12,
          runSpacing: 12,
          children: [
            for (final (index, entry) in summaries.indexed)
              SizedBox(
                width: tileWidth,
                child: _SummaryTile(
                  label: _label(entry.key),
                  value: entry.value.toString(),
                  icon: _summaryIcons[index % _summaryIcons.length],
                ),
              ),
          ],
        );
      },
    );
  }
}

const _summaryIcons = <IconData>[
  Icons.people_alt_outlined,
  Icons.school_outlined,
  Icons.auto_graph_outlined,
  Icons.fact_check_outlined,
  Icons.mark_email_unread_outlined,
];

class _SummaryTile extends StatelessWidget {
  const _SummaryTile({
    required this.label,
    required this.value,
    required this.icon,
  });

  final String label;
  final String value;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Icon(icon, color: Theme.of(context).colorScheme.primary),
            const SizedBox(height: 12),
            Text(
              value,
              style: Theme.of(
                context,
              ).textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.bold),
            ),
            Text(_label(label)),
          ],
        ),
      ),
    );
  }
}

class _ChildSummary extends StatelessWidget {
  const _ChildSummary({required this.child});

  final Map<String, dynamic> child;

  @override
  Widget build(BuildContext context) {
    final attendance = child['attendance'];
    final grades = child['grades'];
    final details = <String>[
      if (child['grade'] != null) 'Grade ${child['grade']}',
      if (child['section'] != null) 'Section ${child['section']}',
      if (attendance is Map<String, dynamic> && attendance['rate'] != null)
        'Attendance ${attendance['rate']}%',
    ];

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              child['name']?.toString() ?? 'Student',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            if (details.isNotEmpty) ...[
              const SizedBox(height: 4),
              Text(details.join(' · ')),
            ],
            if (grades is Map && grades.isNotEmpty) ...[
              const Divider(height: 24),
              Text('Grades', style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              for (final entry in grades.entries)
                Padding(
                  padding: const EdgeInsets.only(bottom: 4),
                  child: Text(
                    '${_label(entry.key.toString())}: ${_display(entry.value)}',
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class FeatureListScreen extends StatelessWidget {
  const FeatureListScreen({
    required this.api,
    required this.role,
    required this.features,
    super.key,
  });

  final TrackedApiClient api;
  final String role;
  final List<ModuleFeature> features;

  @override
  Widget build(BuildContext context) {
    if (features.isEmpty) {
      return const Center(
        child: Text('No features are available for this role.'),
      );
    }

    return ListView(
      padding: const EdgeInsets.all(12),
      children: [
        for (final feature in features)
          Card(
            child: ListTile(
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(14),
              ),
              leading: Icon(feature.icon),
              title: Text(feature.title),
              subtitle: Text('Open ${feature.title.toLowerCase()}'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () {
                Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => ModuleScreen(api: api, feature: feature),
                  ),
                );
              },
            ),
          ),
      ],
    );
  }
}

class ProfileScreen extends StatefulWidget {
  const ProfileScreen({required this.user, required this.onLogout, super.key});

  final Map<String, dynamic> user;
  final Future<void> Function() onLogout;

  @override
  State<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<ProfileScreen> {
  bool _signingOut = false;
  String? _error;

  Future<void> _logout() async {
    setState(() {
      _signingOut = true;
      _error = null;
    });
    try {
      await widget.onLogout();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _signingOut = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final values = <(String, String)>[
      ('Name', widget.user['name']?.toString() ?? '—'),
      ('Email', widget.user['email']?.toString() ?? '—'),
      ('Role', _roleLabel(widget.user['role']?.toString() ?? '')),
      if (widget.user['phone'] != null)
        ('Phone', widget.user['phone'].toString()),
      if (widget.user['school'] != null)
        ('School', widget.user['school'].toString()),
    ];

    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        const CircleAvatar(
          radius: 34,
          child: Icon(Icons.person_outline, size: 36),
        ),
        const SizedBox(height: 12),
        for (final (label, value) in values)
          Card(
            child: ListTile(title: Text(label), subtitle: Text(value)),
          ),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: _signingOut ? null : _logout,
          icon: _signingOut
              ? const SizedBox(
                  width: 18,
                  height: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Icon(Icons.logout),
          label: const Text('Sign out'),
        ),
      ],
    );
  }
}

class _LoadError extends StatelessWidget {
  const _LoadError({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          children: [
            const Icon(Icons.cloud_off_outlined, size: 36),
            const SizedBox(height: 8),
            Text(message, textAlign: TextAlign.center),
            const SizedBox(height: 8),
            TextButton.icon(
              onPressed: onRetry,
              icon: const Icon(Icons.refresh),
              label: const Text('Try again'),
            ),
          ],
        ),
      ),
    );
  }
}

class _EmptyMessage extends StatelessWidget {
  const _EmptyMessage({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.all(24),
    child: Center(child: Text(message, textAlign: TextAlign.center)),
  );
}

String _roleLabel(String role) => switch (role) {
  'admin' => 'Administrator',
  'teacher' => 'Teacher',
  'parent' => 'Parent',
  _ => role,
};

String _label(String value) => value
    .replaceAllMapped(
      RegExp(r'([a-z])([A-Z])'),
      (match) => '${match[1]} ${match[2]}',
    )
    .replaceAll('_', ' ')
    .split(' ')
    .map(
      (word) =>
          word.isEmpty ? word : '${word[0].toUpperCase()}${word.substring(1)}',
    )
    .join(' ');

String _display(Object? value) {
  if (value is List) {
    return value.map((item) => item?.toString() ?? '').join(', ');
  }
  if (value is Map) {
    return value.entries
        .map(
          (entry) =>
              '${_label(entry.key.toString())}: ${_display(entry.value)}',
        )
        .join(' · ');
  }
  return value?.toString() ?? '—';
}
