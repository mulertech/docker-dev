#!/bin/bash

set -e

PROJECT_NAME=$(basename "$(pwd)")
TEMPLATE_URL="https://raw.githubusercontent.com/mulertech/docker-dev/main/templates/apache-html"
DOWNLOAD_DIR=$(mktemp -d)
trap 'rm -rf "$DOWNLOAD_DIR"' EXIT

echo "🚀 Installing Apache HTML Docker environment..."
echo "📁 Project: $PROJECT_NAME"

EXISTING_FILES=""
for file in Dockerfile docker-compose.yml .env; do
    # -L catches a broken symbolic link, which -e reports as missing
    if [ -e "$file" ] || [ -L "$file" ]; then
        EXISTING_FILES="$EXISTING_FILES $file"
    fi
done

if [ -n "$EXISTING_FILES" ]; then
    echo "❌ Installation stopped, nothing was installed. These files already exist:$EXISTING_FILES" >&2
    echo "   Move or delete them, then run the script again." >&2
    exit 1
fi

# Download into a temporary directory, so that a failure leaves the project untouched
download_file() {
    echo "📥 Downloading $1..."

    if ! curl -fsSL -o "$DOWNLOAD_DIR/$1" "$TEMPLATE_URL/$1"; then
        echo "❌ Installation stopped, nothing was installed: $TEMPLATE_URL/$1 could not be downloaded." >&2
        exit 1
    fi
}

download_file "Dockerfile"
download_file "compose.yml"
download_file ".env.example"

cp "$DOWNLOAD_DIR/Dockerfile" "Dockerfile"
cp "$DOWNLOAD_DIR/compose.yml" "docker-compose.yml"

# Auto-detect USER_ID and GROUP_ID
USER_ID=$(id -u)
GROUP_ID=$(id -g)

# Generate unique container name and port (between 8000 and 8999) based on project name
CONTAINER_NAME="apache-html-$PROJECT_NAME"
PORT=$((8000 + $(printf '%s' "$PROJECT_NAME" | cksum | cut -d ' ' -f 1) % 1000))

# Replace default values with detected ones (written to a new file: sed -i differs between macOS and Linux)
sed -e "s/USER_ID=1000/USER_ID=$USER_ID/g" \
    -e "s/GROUP_ID=1000/GROUP_ID=$GROUP_ID/g" \
    -e "s/CONTAINER_NAME_APACHE=apache-html/CONTAINER_NAME_APACHE=$CONTAINER_NAME/g" \
    -e "s/APACHE_PORT=8080/APACHE_PORT=$PORT/g" \
    -e "s|(ex: http://localhost:8080)|http://localhost:$PORT|g" \
    "$DOWNLOAD_DIR/.env.example" > ".env"

echo "✅ Environment configured:"
echo "   - Container: $CONTAINER_NAME"
echo "   - Port: $PORT"

# Create a simple index.html if it doesn't exist
if [ ! -f "index.html" ]; then
    cat > index.html << 'EOF'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Apache HTML Docker Environment</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 800px;
            margin: 50px auto;
            padding: 20px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        .container {
            background: rgba(255,255,255,0.1);
            padding: 40px;
            border-radius: 10px;
            text-align: center;
        }
        h1 { margin-bottom: 30px; }
        .commands {
            background: rgba(0,0,0,0.2);
            padding: 20px;
            border-radius: 5px;
            margin: 20px 0;
            text-align: left;
        }
        code {
            background: rgba(255,255,255,0.2);
            padding: 2px 6px;
            border-radius: 3px;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>🚀 Apache HTML Environment Ready!</h1>
        <p>Your Apache server is running and serving HTML/CSS files.</p>
        
        <div class="commands">
            <h3>📋 Quick Commands:</h3>
            <p><strong>Start:</strong> <code>docker compose up -d</code></p>
            <p><strong>Stop:</strong> <code>docker compose down</code></p>
            <p><strong>Logs:</strong> <code>docker compose logs -f</code></p>
        </div>
        
        <p>Edit this <code>index.html</code> file to get started!</p>
    </div>
</body>
</html>
EOF
    echo "📄 Created sample index.html"
fi

echo ""
echo "🎉 Apache HTML environment installed successfully!"
echo ""
echo "📋 Next steps:"
echo "   docker compose up -d"
echo ""
echo "🌐 Your server will be available at: http://localhost:$PORT"
