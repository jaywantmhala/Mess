import 'dart:math' as math;
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:video_player/video_player.dart';
import '../theme/app_theme.dart';

/// Displays `assets/videos/vendor.mp4` on the vendor home screen in its natural
/// portrait aspect ratio with dedicated header and control bars outside the
/// video frame so controls never overlap the video content or surrounding UI.
class VendorGuideVideoCard extends StatefulWidget {
  final ValueListenable<bool>? isActiveListenable;
  final String assetPath;

  const VendorGuideVideoCard({
    super.key,
    this.isActiveListenable,
    this.assetPath = 'assets/videos/vendor.mp4',
  });

  @override
  State<VendorGuideVideoCard> createState() => _VendorGuideVideoCardState();
}

class _VendorGuideVideoCardState extends State<VendorGuideVideoCard>
    with WidgetsBindingObserver {
  static const double _defaultAspectRatio = 9 / 16;
  static const Duration _initialPreviewPosition = Duration(milliseconds: 1200);

  VideoPlayerController? _controller;
  bool _isInitialized = false;
  bool _hasError = false;
  bool _isFullscreen = false;
  bool _userPaused = false;
  bool _wasPlayingBeforePause = false;
  bool _isCurrentRoute = true;
  bool _isTabActive = true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _isTabActive = widget.isActiveListenable?.value ?? true;
    widget.isActiveListenable?.addListener(_handleActiveChanged);
    _initializePlayer();
  }

  @override
  void didUpdateWidget(covariant VendorGuideVideoCard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.isActiveListenable != widget.isActiveListenable) {
      oldWidget.isActiveListenable?.removeListener(_handleActiveChanged);
      _isTabActive = widget.isActiveListenable?.value ?? true;
      widget.isActiveListenable?.addListener(_handleActiveChanged);
      _syncPlaybackForVisibility();
    }
    if (oldWidget.assetPath != widget.assetPath) {
      _disposeController();
      _initializePlayer();
    }
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final isCurrent = ModalRoute.of(context)?.isCurrent ?? true;
    if (isCurrent != _isCurrentRoute) {
      _isCurrentRoute = isCurrent;
      if (!_isFullscreen) {
        _syncPlaybackForVisibility();
      }
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.inactive ||
        state == AppLifecycleState.paused ||
        state == AppLifecycleState.hidden ||
        state == AppLifecycleState.detached) {
      _pauseForBackground();
    } else if (state == AppLifecycleState.resumed) {
      _resumeIfEligible();
    }
  }

  Future<void> _initializePlayer() async {
    setState(() {
      _isInitialized = false;
      _hasError = false;
    });

    final controller = VideoPlayerController.asset(
      widget.assetPath,
      videoPlayerOptions: VideoPlayerOptions(
        mixWithOthers: true,
        allowBackgroundPlayback: false,
      ),
    );
    _controller = controller;

    try {
      await controller.initialize();
      if (!mounted || _controller != controller) {
        await controller.dispose();
        return;
      }

      await controller.setLooping(true);
      await controller.setVolume(0.0);

      // Frame 00:00 of vendor.mp4 is blank white; start slightly past fade-in.
      if (controller.value.duration > _initialPreviewPosition) {
        await controller.seekTo(_initialPreviewPosition);
      }

      if (!mounted || _controller != controller) {
        return;
      }

      setState(() {
        _isInitialized = true;
      });

      if (_canAutoPlay && !_userPaused) {
        await controller.play();
      }
    } catch (e) {
      debugPrint('VendorGuideVideoCard: Failed to initialize video: $e');
      if (mounted && _controller == controller) {
        setState(() {
          _hasError = true;
        });
      }
    }
  }

  bool get _canAutoPlay => _isTabActive && (_isCurrentRoute || _isFullscreen);

  void _handleActiveChanged() {
    final nextActive = widget.isActiveListenable?.value ?? true;
    if (nextActive != _isTabActive) {
      _isTabActive = nextActive;
      _syncPlaybackForVisibility();
    }
  }

  void _syncPlaybackForVisibility() {
    if (!_isInitialized || _controller == null) return;
    if (_canAutoPlay) {
      _resumeIfEligible();
    } else {
      _pauseForBackground();
    }
  }

  void _pauseForBackground() {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;
    if (controller.value.isPlaying) {
      _wasPlayingBeforePause = true;
      controller.pause();
    }
  }

  void _resumeIfEligible() {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;
    if (_canAutoPlay && !_userPaused && _wasPlayingBeforePause) {
      _wasPlayingBeforePause = false;
      controller.play();
    }
  }

  Future<void> _togglePlayPause() async {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;

    if (controller.value.isPlaying) {
      _userPaused = true;
      _wasPlayingBeforePause = false;
      await controller.pause();
    } else {
      _userPaused = false;
      await controller.play();
    }
  }

  Future<void> _toggleMute() async {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;

    final isMuted = controller.value.volume == 0.0;
    await controller.setVolume(isMuted ? 1.0 : 0.0);
  }

  Future<void> _replay() async {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;

    _userPaused = false;
    await controller.seekTo(Duration.zero);
    await controller.play();
  }

  Future<void> _openFullscreen() async {
    final controller = _controller;
    if (controller == null || !_isInitialized) return;

    setState(() {
      _isFullscreen = true;
    });

    // Enable audio automatically if still muted when entering fullscreen.
    if (controller.value.volume == 0.0) {
      await controller.setVolume(1.0);
    }
    if (!controller.value.isPlaying) {
      _userPaused = false;
      await controller.play();
    }

    if (!mounted) return;

    await Navigator.of(context).push<void>(
      MaterialPageRoute<void>(
        builder: (_) => _FullscreenVendorVideoPage(controller: controller),
      ),
    );

    if (!mounted) return;
    setState(() {
      _isFullscreen = false;
    });

    if (!_canAutoPlay) {
      _pauseForBackground();
    } else {
      _userPaused = !controller.value.isPlaying;
    }
  }

  void _disposeController() {
    final controller = _controller;
    _controller = null;
    controller?.dispose();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    widget.isActiveListenable?.removeListener(_handleActiveChanged);
    _disposeController();
    super.dispose();
  }

  String _formatDuration(Duration duration) {
    final totalSeconds = duration.inSeconds;
    final minutes = (totalSeconds ~/ 60).toString().padLeft(2, '0');
    final seconds = (totalSeconds % 60).toString().padLeft(2, '0');
    return '$minutes:$seconds';
  }

  @override
  Widget build(BuildContext context) {
    final screenHeight = MediaQuery.sizeOf(context).height;
    final maxVideoHeight = (screenHeight * 0.56).clamp(300.0, 520.0);

    return Container(
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: const Color(0xFFE2E8F0)),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withValues(alpha: 0.04),
            blurRadius: 14,
            offset: const Offset(0, 5),
          ),
        ],
      ),
      padding: const EdgeInsets.all(14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          // 1. Dedicated header row ABOVE the video (no overlap)
          Row(
            children: [
              Container(
                width: 38,
                height: 38,
                decoration: BoxDecoration(
                  color: const Color(0xFFFFF0E6),
                  borderRadius: BorderRadius.circular(11),
                ),
                child: const Icon(
                  Icons.play_circle_filled_rounded,
                  color: AppColors.primary,
                  size: 22,
                ),
              ),
              const SizedBox(width: 10),
              const Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Vendor Partner Guide',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 15,
                        fontWeight: FontWeight.w800,
                        color: AppColors.ink,
                      ),
                    ),
                    SizedBox(height: 1),
                    Text(
                      'Watch orders, delivery & payout rules',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 11.5,
                        fontWeight: FontWeight.w500,
                        color: AppColors.textSecondary,
                      ),
                    ),
                  ],
                ),
              ),
              if (_isInitialized) ...[
                const SizedBox(width: 8),
                InkWell(
                  onTap: _openFullscreen,
                  borderRadius: BorderRadius.circular(10),
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 10,
                      vertical: 6,
                    ),
                    decoration: BoxDecoration(
                      color: const Color(0xFFF8FAFC),
                      borderRadius: BorderRadius.circular(10),
                      border: Border.all(color: const Color(0xFFE2E8F0)),
                    ),
                    child: const Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(
                          Icons.fullscreen_rounded,
                          size: 16,
                          color: AppColors.ink,
                        ),
                        SizedBox(width: 4),
                        Text(
                          'Full',
                          style: TextStyle(
                            fontSize: 11.5,
                            fontWeight: FontWeight.w700,
                            color: AppColors.ink,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ],
            ],
          ),
          const SizedBox(height: 12),

          // 2. Clean portrait video frame with exact aspect ratio
          LayoutBuilder(
            builder: (context, constraints) {
              final rawRatio = (_isInitialized &&
                      _controller != null &&
                      _controller!.value.aspectRatio > 0)
                  ? _controller!.value.aspectRatio
                  : _defaultAspectRatio;
              final videoWidth =
                  math.min(constraints.maxWidth, maxVideoHeight * rawRatio);
              final videoHeight = videoWidth / rawRatio;

              return Center(
                child: Container(
                  width: videoWidth,
                  height: videoHeight,
                  decoration: BoxDecoration(
                    color: const Color(0xFF0F172A),
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(
                      color: const Color(0xFFE2E8F0),
                      width: 1,
                    ),
                  ),
                  child: ClipRRect(
                    borderRadius: BorderRadius.circular(15),
                    child: _buildVideoSurface(rawRatio),
                  ),
                ),
              );
            },
          ),

          // 3. Dedicated controls bar BELOW the video (zero overlap on video text)
          if (_isInitialized && _controller != null) ...[
            const SizedBox(height: 12),
            ValueListenableBuilder<VideoPlayerValue>(
              valueListenable: _controller!,
              builder: (context, value, _) {
                final durationMs = value.duration.inMilliseconds;
                final positionMs = value.position.inMilliseconds.clamp(
                  0,
                  durationMs > 0 ? durationMs : 1,
                );
                final isMuted = value.volume == 0.0;
                final isPlaying = value.isPlaying;

                return Container(
                  padding: const EdgeInsets.fromLTRB(10, 6, 10, 10),
                  decoration: BoxDecoration(
                    color: const Color(0xFFF8FAFC),
                    borderRadius: BorderRadius.circular(14),
                    border: Border.all(color: const Color(0xFFE2E8F0)),
                  ),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      SliderTheme(
                        data: SliderTheme.of(context).copyWith(
                          trackHeight: 3.5,
                          thumbShape: const RoundSliderThumbShape(
                            enabledThumbRadius: 6,
                          ),
                          overlayShape: const RoundSliderOverlayShape(
                            overlayRadius: 12,
                          ),
                          activeTrackColor: AppColors.primary,
                          inactiveTrackColor: const Color(0xFFE2E8F0),
                          thumbColor: AppColors.primary,
                        ),
                        child: Slider(
                          value: positionMs.toDouble(),
                          min: 0.0,
                          max: (durationMs > 0 ? durationMs : 1).toDouble(),
                          onChanged: durationMs > 0
                              ? (ms) {
                                  _controller?.seekTo(
                                    Duration(milliseconds: ms.round()),
                                  );
                                }
                              : null,
                        ),
                      ),
                      Row(
                        children: [
                          _ControlIconButton(
                            icon: isPlaying
                                ? Icons.pause_rounded
                                : Icons.play_arrow_rounded,
                            tooltip: isPlaying ? 'Pause' : 'Play',
                            filled: true,
                            onTap: _togglePlayPause,
                          ),
                          const SizedBox(width: 8),
                          _ControlIconButton(
                            icon: Icons.replay_rounded,
                            tooltip: 'Restart',
                            onTap: _replay,
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              '${_formatDuration(value.position)} / ${_formatDuration(value.duration)}',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(
                                fontSize: 11.5,
                                fontWeight: FontWeight.w700,
                                color: AppColors.textSecondary,
                                fontFeatures: [FontFeature.tabularFigures()],
                              ),
                            ),
                          ),
                          const SizedBox(width: 8),
                          InkWell(
                            onTap: _toggleMute,
                            borderRadius: BorderRadius.circular(20),
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 10,
                                vertical: 6,
                              ),
                              decoration: BoxDecoration(
                                color: isMuted
                                    ? const Color(0xFFFFF0E6)
                                    : const Color(0xFFECFDF5),
                                borderRadius: BorderRadius.circular(20),
                                border: Border.all(
                                  color: isMuted
                                      ? const Color(0xFFFED7AA)
                                      : const Color(0xFFA7F3D0),
                                ),
                              ),
                              child: Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Icon(
                                    isMuted
                                        ? Icons.volume_off_rounded
                                        : Icons.volume_up_rounded,
                                    size: 15,
                                    color: isMuted
                                        ? AppColors.primaryDeep
                                        : AppColors.accent,
                                  ),
                                  const SizedBox(width: 4),
                                  Text(
                                    isMuted ? 'Sound Off' : 'Sound On',
                                    style: TextStyle(
                                      fontSize: 11,
                                      fontWeight: FontWeight.w800,
                                      color: isMuted
                                          ? AppColors.primaryDeep
                                          : AppColors.accent,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                );
              },
            ),
          ],
        ],
      ),
    );
  }

  Widget _buildVideoSurface(double aspectRatio) {
    if (_hasError) {
      return Container(
        color: const Color(0xFFF8FAFC),
        padding: const EdgeInsets.all(20),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Icon(
              Icons.videocam_off_rounded,
              color: AppColors.textHint,
              size: 40,
            ),
            const SizedBox(height: 10),
            const Text(
              'Video could not be loaded',
              textAlign: TextAlign.center,
              style: TextStyle(
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: AppColors.ink,
              ),
            ),
            const SizedBox(height: 10),
            OutlinedButton.icon(
              onPressed: _initializePlayer,
              style: OutlinedButton.styleFrom(
                minimumSize: const Size(120, 38),
                padding: const EdgeInsets.symmetric(horizontal: 14),
                side: const BorderSide(color: AppColors.primary),
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(10),
                ),
              ),
              icon: const Icon(Icons.refresh_rounded, size: 16),
              label: const Text(
                'Retry',
                style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w700),
              ),
            ),
          ],
        ),
      );
    }

    final controller = _controller;
    if (!_isInitialized || controller == null) {
      return const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            CircularProgressIndicator(
              color: AppColors.primary,
              strokeWidth: 2.5,
            ),
            SizedBox(height: 10),
            Text(
              'Loading guide video...',
              style: TextStyle(
                color: Colors.white70,
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
        ),
      );
    }

    if (_isFullscreen) {
      return const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.open_in_full_rounded, color: Colors.white70, size: 32),
            SizedBox(height: 8),
            Text(
              'Playing in fullscreen',
              style: TextStyle(
                color: Colors.white70,
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
        ),
      );
    }

    return ValueListenableBuilder<VideoPlayerValue>(
      valueListenable: controller,
      builder: (context, value, _) {
        return GestureDetector(
          behavior: HitTestBehavior.opaque,
          onTap: _togglePlayPause,
          child: Stack(
            alignment: Alignment.center,
            children: [
              Center(
                child: AspectRatio(
                  aspectRatio: aspectRatio,
                  child: VideoPlayer(controller),
                ),
              ),
              if (!value.isPlaying)
                Container(
                  width: 56,
                  height: 56,
                  decoration: BoxDecoration(
                    color: Colors.black.withValues(alpha: 0.62),
                    shape: BoxShape.circle,
                    border: Border.all(
                      color: Colors.white.withValues(alpha: 0.9),
                      width: 1.5,
                    ),
                  ),
                  child: const Icon(
                    Icons.play_arrow_rounded,
                    color: Colors.white,
                    size: 34,
                  ),
                ),
            ],
          ),
        );
      },
    );
  }
}

class _ControlIconButton extends StatelessWidget {
  final IconData icon;
  final String tooltip;
  final VoidCallback onTap;
  final bool filled;

  const _ControlIconButton({
    required this.icon,
    required this.tooltip,
    required this.onTap,
    this.filled = false,
  });

  @override
  Widget build(BuildContext context) {
    return Tooltip(
      message: tooltip,
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(10),
        child: Container(
          width: 34,
          height: 34,
          decoration: BoxDecoration(
            color: filled ? AppColors.primary : Colors.white,
            borderRadius: BorderRadius.circular(10),
            border: filled ? null : Border.all(color: const Color(0xFFE2E8F0)),
          ),
          child: Icon(
            icon,
            size: 20,
            color: filled ? Colors.white : AppColors.ink,
          ),
        ),
      ),
    );
  }
}

class _FullscreenVendorVideoPage extends StatefulWidget {
  final VideoPlayerController controller;

  const _FullscreenVendorVideoPage({required this.controller});

  @override
  State<_FullscreenVendorVideoPage> createState() =>
      _FullscreenVendorVideoPageState();
}

class _FullscreenVendorVideoPageState extends State<_FullscreenVendorVideoPage> {
  String _formatDuration(Duration duration) {
    final totalSeconds = duration.inSeconds;
    final minutes = (totalSeconds ~/ 60).toString().padLeft(2, '0');
    final seconds = (totalSeconds % 60).toString().padLeft(2, '0');
    return '$minutes:$seconds';
  }

  @override
  Widget build(BuildContext context) {
    final controller = widget.controller;
    final aspectRatio =
        controller.value.aspectRatio > 0 ? controller.value.aspectRatio : 9 / 16;

    return Scaffold(
      backgroundColor: Colors.black,
      body: SafeArea(
        child: Column(
          children: [
            // Top bar above the video (no overlap)
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              child: Row(
                children: [
                  IconButton(
                    onPressed: () => Navigator.of(context).pop(),
                    icon: const Icon(
                      Icons.close_rounded,
                      color: Colors.white,
                      size: 26,
                    ),
                    tooltip: 'Close',
                  ),
                  const Expanded(
                    child: Text(
                      'Hungrily Vendor Guide',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        color: Colors.white,
                        fontSize: 16,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                ],
              ),
            ),

            // Centered portrait video with full visibility
            Expanded(
              child: Center(
                child: ValueListenableBuilder<VideoPlayerValue>(
                  valueListenable: controller,
                  builder: (context, value, _) {
                    return GestureDetector(
                      behavior: HitTestBehavior.opaque,
                      onTap: () {
                        if (value.isPlaying) {
                          controller.pause();
                        } else {
                          controller.play();
                        }
                      },
                      child: AspectRatio(
                        aspectRatio: aspectRatio,
                        child: Stack(
                          alignment: Alignment.center,
                          children: [
                            VideoPlayer(controller),
                            if (!value.isPlaying)
                              Container(
                                width: 64,
                                height: 64,
                                decoration: BoxDecoration(
                                  color: Colors.black.withValues(alpha: 0.65),
                                  shape: BoxShape.circle,
                                  border: Border.all(
                                    color: Colors.white,
                                    width: 1.5,
                                  ),
                                ),
                                child: const Icon(
                                  Icons.play_arrow_rounded,
                                  color: Colors.white,
                                  size: 38,
                                ),
                              ),
                          ],
                        ),
                      ),
                    );
                  },
                ),
              ),
            ),

            // Bottom control bar below the video (no overlap)
            ValueListenableBuilder<VideoPlayerValue>(
              valueListenable: controller,
              builder: (context, value, _) {
                final durationMs = value.duration.inMilliseconds;
                final positionMs = value.position.inMilliseconds.clamp(
                  0,
                  durationMs > 0 ? durationMs : 1,
                );
                final isMuted = value.volume == 0.0;

                return Container(
                  padding: const EdgeInsets.fromLTRB(16, 6, 16, 14),
                  color: Colors.black,
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      SliderTheme(
                        data: SliderTheme.of(context).copyWith(
                          trackHeight: 4,
                          thumbShape: const RoundSliderThumbShape(
                            enabledThumbRadius: 7,
                          ),
                          activeTrackColor: AppColors.primary,
                          inactiveTrackColor: Colors.white24,
                          thumbColor: AppColors.primary,
                        ),
                        child: Slider(
                          value: positionMs.toDouble(),
                          min: 0.0,
                          max: (durationMs > 0 ? durationMs : 1).toDouble(),
                          onChanged: durationMs > 0
                              ? (ms) {
                                  controller.seekTo(
                                    Duration(milliseconds: ms.round()),
                                  );
                                }
                              : null,
                        ),
                      ),
                      Row(
                        children: [
                          IconButton(
                            onPressed: () {
                              if (value.isPlaying) {
                                controller.pause();
                              } else {
                                controller.play();
                              }
                            },
                            icon: Icon(
                              value.isPlaying
                                  ? Icons.pause_circle_filled_rounded
                                  : Icons.play_circle_filled_rounded,
                              color: AppColors.primary,
                              size: 34,
                            ),
                          ),
                          IconButton(
                            onPressed: () async {
                              await controller.seekTo(Duration.zero);
                              await controller.play();
                            },
                            icon: const Icon(
                              Icons.replay_rounded,
                              color: Colors.white,
                              size: 24,
                            ),
                          ),
                          const SizedBox(width: 6),
                          Expanded(
                            child: Text(
                              '${_formatDuration(value.position)} / ${_formatDuration(value.duration)}',
                              style: const TextStyle(
                                color: Colors.white70,
                                fontSize: 12.5,
                                fontWeight: FontWeight.w600,
                                fontFeatures: [FontFeature.tabularFigures()],
                              ),
                            ),
                          ),
                          TextButton.icon(
                            onPressed: () {
                              controller.setVolume(isMuted ? 1.0 : 0.0);
                            },
                            icon: Icon(
                              isMuted
                                  ? Icons.volume_off_rounded
                                  : Icons.volume_up_rounded,
                              color: Colors.white,
                              size: 20,
                            ),
                            label: Text(
                              isMuted ? 'Muted' : 'Sound On',
                              style: const TextStyle(
                                color: Colors.white,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                );
              },
            ),
          ],
        ),
      ),
    );
  }
}
