# MOV -> MP4 converter: PHP 8.3 + FFmpeg, served by the built-in PHP server.
#
# Build:  docker build -t mov-mp4 .
# Run:    docker run -p 8080:8080 \
#           -e API_TOKEN=change-me \
#           -e MAX_UPLOAD_BYTES=1073741824 \
#           -v mov_mp4_storage:/app/storage \
#           mov-mp4
#
# Then open http://localhost:8080
FROM php:8.3-cli

# FFmpeg + ffprobe (the whole reason this app exists).
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg \
    && rm -rf /var/lib/apt/lists/*

# PHP upload limits (mirrors public/.user.ini for the CLI server).
RUN { \
      echo 'upload_max_filesize=1024M'; \
      echo 'post_max_size=1024M'; \
      echo 'max_execution_time=120'; \
      echo 'memory_limit=256M'; \
    } > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /app
COPY . /app

# Storage lives outside the webroot; make it writable and persistable via a volume.
RUN mkdir -p /app/storage/jobs && chmod -R 0770 /app/storage
VOLUME ["/app/storage"]

EXPOSE 8080

# Serve only the public/ directory as the webroot.
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
