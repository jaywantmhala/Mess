import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
// ignore: depend_on_referenced_packages
import 'package:video_player_platform_interface/video_player_platform_interface.dart';
import 'package:first_demo/widgets/customer_guide_video_card.dart';

class _FakeVideoPlayerPlatform extends VideoPlayerPlatform {
  final Size videoSize;
  final Duration videoDuration;
  final bool shouldFailInit;

  final Map<int, StreamController<VideoEvent>> _controllers = {};
  final List<String?> createdAssets = [];
  final Map<int, bool> playingState = {};
  final Map<int, double> volumeState = {};
  final Map<int, Duration> positionState = {};
  int _nextId = 1;

  _FakeVideoPlayerPlatform({
    this.videoSize = const Size(720, 1280),
    this.videoDuration = const Duration(seconds: 56),
    this.shouldFailInit = false,
  });

  @override
  Future<void> init() async {}

  @override
  Future<void> dispose(int playerId) async {
    await _controllers.remove(playerId)?.close();
  }

  @override
  Future<int?> createWithOptions(VideoCreationOptions options) async {
    if (shouldFailInit) {
      throw StateError('Simulated player initialization failure');
    }
    final id = _nextId++;
    createdAssets.add(options.dataSource.asset);
    playingState[id] = false;
    volumeState[id] = 1.0;
    positionState[id] = Duration.zero;
    final streamController = StreamController<VideoEvent>();
    _controllers[id] = streamController;
    scheduleMicrotask(() {
      if (!streamController.isClosed) {
        streamController.add(
          VideoEvent(
            eventType: VideoEventType.initialized,
            duration: videoDuration,
            size: videoSize,
          ),
        );
      }
    });
    return id;
  }

  @override
  Stream<VideoEvent> videoEventsFor(int playerId) {
    return _controllers[playerId]?.stream ?? const Stream.empty();
  }

  @override
  Future<void> setLooping(int playerId, bool looping) async {}

  @override
  Future<void> play(int playerId) async {
    playingState[playerId] = true;
  }

  @override
  Future<void> pause(int playerId) async {
    playingState[playerId] = false;
  }

  @override
  Future<void> setVolume(int playerId, double volume) async {
    volumeState[playerId] = volume;
  }

  @override
  Future<void> seekTo(int playerId, Duration position) async {
    positionState[playerId] = position;
  }

  @override
  Future<void> setPlaybackSpeed(int playerId, double speed) async {}

  @override
  Future<Duration> getPosition(int playerId) async {
    return positionState[playerId] ?? Duration.zero;
  }

  @override
  Widget buildViewWithOptions(VideoViewOptions options) {
    return Container(
      key: ValueKey('video_surface_${options.playerId}'),
      color: Colors.amber,
    );
  }

  @override
  Future<void> setMixWithOthers(bool mixWithOthers) async {}

  @override
  Future<void> setAllowBackgroundPlayback(bool allowBackgroundPlayback) async {}

  @override
  Future<void> setPreventsDisplaySleepDuringVideoPlayback(
    int playerId,
    bool preventsDisplaySleepDuringVideoPlayback,
  ) async {}
}

void main() {
  late VideoPlayerPlatform originalPlatform;

  setUp(() {
    originalPlatform = VideoPlayerPlatform.instance;
  });

  tearDown(() {
    VideoPlayerPlatform.instance = originalPlatform;
  });

  testWidgets(
    'CustomerGuideVideoCard loads customer.mp4 without overlap across phone widths',
    (WidgetTester tester) async {
      final fakePlatform = _FakeVideoPlayerPlatform(
        videoSize: const Size(720, 1280),
        videoDuration: const Duration(seconds: 56),
      );
      VideoPlayerPlatform.instance = fakePlatform;
      final activeNotifier = ValueNotifier<bool>(true);
      addTearDown(activeNotifier.dispose);

      await tester.binding.setSurfaceSize(const Size(360, 780));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              padding: const EdgeInsets.all(14),
              child: CustomerGuideVideoCard(isActiveListenable: activeNotifier),
            ),
          ),
        ),
      );

      await tester.pump();
      await tester.pump(const Duration(milliseconds: 50));
      await tester.pump(const Duration(milliseconds: 50));

      expect(fakePlatform.createdAssets, ['assets/videos/customer.mp4']);
      expect(fakePlatform.playingState[1], isTrue);
      expect(fakePlatform.volumeState[1], 0.0);
      expect(find.text('How Hungrily Works'), findsOneWidget);
      expect(find.text('Sound Off'), findsOneWidget);
      expect(find.byKey(const ValueKey('video_surface_1')), findsOneWidget);

      final headerRect = tester.getRect(find.text('How Hungrily Works'));
      final videoRect =
          tester.getRect(find.byKey(const ValueKey('video_surface_1')));
      final controlsRect = tester.getRect(find.text('Sound Off'));

      expect(headerRect.bottom, lessThanOrEqualTo(videoRect.top));
      expect(videoRect.bottom, lessThanOrEqualTo(controlsRect.top));

      // Portrait 9:16 aspect ratio preserved (720 / 1280 = 0.5625)
      final renderedRatio = videoRect.width / videoRect.height;
      expect(renderedRatio, closeTo(9 / 16, 0.02));

      // Toggle sound on
      await tester.tap(find.text('Sound Off'));
      await tester.pump();
      expect(fakePlatform.volumeState[1], 1.0);
      expect(find.text('Sound On'), findsOneWidget);

      // Switching away from Home tab pauses video
      activeNotifier.value = false;
      await tester.pump();
      expect(fakePlatform.playingState[1], isFalse);

      // Switching back resumes video
      activeNotifier.value = true;
      await tester.pump();
      expect(fakePlatform.playingState[1], isTrue);

      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pump();
    },
  );

  testWidgets(
    'CustomerGuideVideoCard shows retry state gracefully on error',
    (WidgetTester tester) async {
      final fakePlatform = _FakeVideoPlayerPlatform(shouldFailInit: true);
      VideoPlayerPlatform.instance = fakePlatform;

      await tester.pumpWidget(
        const MaterialApp(
          home: Scaffold(
            body: Padding(
              padding: EdgeInsets.all(14),
              child: CustomerGuideVideoCard(),
            ),
          ),
        ),
      );

      await tester.pump();
      await tester.pump();

      expect(find.text('Video could not be loaded'), findsOneWidget);
      expect(find.text('Retry'), findsOneWidget);

      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pump();
    },
  );
}
