FROM httpd:2.4-alpine

ARG USER_ID=1000
ARG GROUP_ID=1000

# Recreate www-data with the ids of the host user, which decide the rights on the mounted project.
# A group already holding the id (20 on Alpine, the default group of macOS) is renamed: addgroup would refuse it.
RUN deluser www-data 2>/dev/null || true \
    && if getent group www-data ; then delgroup www-data; fi \
    && if getent group ${GROUP_ID}; then \
        sed -i -E "s/^[^:]+:([^:]*):${GROUP_ID}:.*/www-data:\1:${GROUP_ID}:/" /etc/group; \
    else \
        addgroup -g ${GROUP_ID} -S www-data; \
    fi \
    && adduser -u ${USER_ID} -D -S -G www-data www-data

# Change ownership of web directory and logs directory
RUN chown -R www-data:www-data /usr/local/apache2/htdocs/ \
    && chown -R www-data:www-data /usr/local/apache2/logs/ \
    && chmod -R 755 /usr/local/apache2/htdocs/ \
    && chmod -R 755 /usr/local/apache2/logs/

WORKDIR /usr/local/apache2/htdocs/
EXPOSE 80

# Run as www-data user for security
USER www-data

CMD ["httpd-foreground"]
