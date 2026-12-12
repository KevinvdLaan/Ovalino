(function() {
    'use strict';

    if (typeof L === 'undefined') { console.error('Leaflet library not loaded'); return; }

var map = null;
var popupOpen = false;
var markerStore = {}; 
var loadedStops = [];
var routeLayer = L.layerGroup();
var routeRenderer = null;
var routeFeatureLayers = [];
var routeRequestId = 0;
var stopRequestId = 0;
var routeCoverage = null;
var pendingRouteCoverage = null;
var pendingRouteRender = null;
var pendingStopsRender = null;
var activeRoutePopup = null;
var connectionColors = {};
var nextColorIndexes = {};
var departureCache = {};
var trainRouteCache = {};
var trainRouteCacheOrder = [];
var trainRouteCacheLimit = 256;
var facilityFilters = {
    wheelchairAccessible: false,
    bicycleParking: false
};

var clusters = L.markerClusterGroup({
    maxClusterRadius: 60,
    disableClusteringAtZoom: 16,
    spiderfyOnMaxZoom: true,
    iconCreateFunction: function(cluster) {
        var count = cluster.getChildCount();
        var size = 'small';
        var radius = 20;
        if (count > 10) {
            size = 'medium';
            radius = 25;
        }
        if (count > 50) {
            size = 'large';
            radius = 30;
        }
        return L.divIcon({
            html: '<div style="width:' + (radius * 2) + 'px;height:' + (radius * 2) + 'px;background-color:#861121;border-radius:50%;display:flex;align-items:center;justify-content:center;color:white;font-weight:bold;font-size:12px;border:3px solid white;box-shadow:0 4px 8px rgba(0,0,0,0.2);">' +
                count + '</div>',
            iconSize: [radius * 2, radius * 2],
            className: 'ovrp-marker-cluster-' + size,
        });
    },
});

var config = window.ovrepMapConfig || {};
var ajaxUrl = config.ajaxUrl || '/wp-admin/admin-ajax.php';
var scheduleBaseUrl = config.scheduleBaseUrl || '/';

function getServiceDate() {
    try {
        var now = new Date();
        var parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Europe/Amsterdam',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            hour12: false
        }).formatToParts(now);

        var year = '', month = '', day = '', hour = 0;
        for (var i = 0; i < parts.length; i++) {
            if (parts[i].type === 'year') year = parts[i].value;
            if (parts[i].type === 'month') month = parts[i].value;
            if (parts[i].type === 'day') day = parts[i].value;
            if (parts[i].type === 'hour') hour = parseInt(parts[i].value, 10);
        }

        var d = new Date(Date.UTC(parseInt(year, 10), parseInt(month, 10) - 1, parseInt(day, 10)));
        if (hour < 4) {
            d.setUTCDate(d.getUTCDate() - 1);
        }

        var resYear = d.getUTCFullYear();
        var resMonth = String(d.getUTCMonth() + 1).padStart(2, '0');
        var resDay = String(d.getUTCDate()).padStart(2, '0');

        return resYear + '-' + resMonth + '-' + resDay;
    } catch (e) {
        return config.currentServiceDate || new Date().toISOString().split('T')[0];
    }
}

function initMap() {
    var mapContainer = document.getElementById('ovrp-map');
    if (!mapContainer) {
        console.error('Map container not found');
        return;
    }

    map = L.map(mapContainer);
    if (Array.isArray(config.defaultBounds) && config.defaultBounds.length === 2 && !config.hasCustomView && mapContainer.clientWidth > 0 && mapContainer.clientHeight > 0) {
        map.fitBounds(config.defaultBounds, { padding: [16, 16] });
    } else {
        map.setView([config.centerLat, config.centerLon], config.defaultZoom || 8);
    }
    routeRenderer = L.canvas({ padding: 0.5 });

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '© OpenStreetMap contributors | <a href="https://www.ovnieuwsuitgroningen.nl/ovalino" target="_blank">Ovalino</a>',
        maxZoom: 19,
    }).addTo(map);

    clusters.addTo(map);
    routeLayer.addTo(map);
    createFacilityFilterControl().addTo(map);

    map.on('popupopen', function(event) {
        popupOpen = true;
        var source = event.popup && event.popup._source;
        if (source && source.ovrpStop) {
            loadStopDepartures(source.ovrpStop, event.popup);
        }
    });
    map.on('popupclose', function(event) {
        popupOpen = false;
        if (activeRoutePopup && event.popup === activeRoutePopup) {
            activeRoutePopup = null;
        }
        setTimeout(flushPendingMapRenders, 0);
    });

    var loadDebounceTimer = null;
    var lastBoundsStr = '';

    function onMapChange() {
        if (loadDebounceTimer) clearTimeout(loadDebounceTimer);
        loadDebounceTimer = setTimeout(function() {
            var bounds = map.getBounds();
            var boundsStr = bounds.getNorth() + ',' + bounds.getSouth() + ',' + bounds.getEast() + ',' + bounds.getWest() + ',' + map.getZoom();
            if (boundsStr === lastBoundsStr) return;
            lastBoundsStr = boundsStr;
            loadStops(bounds);
            loadRoutes(bounds);
        }, 250);
    }

    map.on('moveend', function () {
        if (popupOpen) return;
        onMapChange();
    });

    onMapChange();

    if (navigator.geolocation) {
        var locateControl = new (L.Control.extend({
            includes: L.Mixin.Events,
            options: {
                position: 'topleft'
            },
            onAdd: function (map) {
                var className = 'leaflet-control-locate',
                    container = L.DomUtil.create('div', className + ' leaflet-bar leaflet-control');

                var link = L.DomUtil.create('a', className + '-button', container);
                link.href = '#';
                link.title = 'Toon mijn locatie';
                link.innerHTML = '📍';
                link.style.fontSize = '18px';
                link.style.display = 'flex';
                link.style.alignItems = 'center';
                link.style.justifyContent = 'center';
                link.style.width = '36px';
                link.style.height = '36px';
                link.style.color = '#861121';
                link.style.textDecoration = 'none';
                link.style.cursor = 'pointer';

                L.DomEvent.on(link, 'click', L.DomEvent.preventDefault);
                L.DomEvent.on(link, 'click', function() {
                    navigator.geolocation.getCurrentPosition(function(position) {
                        var lat = position.coords.latitude;
                        var lon = position.coords.longitude;
                        map.setView([lat, lon], 14);
                        L.marker([lat, lon]).addTo(map).bindPopup('Uw huidige locatie').openPopup();
                    }, function(error) {
                        alert('Locatie kon niet worden bepaald: ' + error.message);
                    });
                });

                return container;
            }
        }))();
        
        locateControl.addTo(map);
    }
}

function createFacilityFilterControl() {
    return new (L.Control.extend({
        options: {
            position: 'topright'
        },
        onAdd: function() {
            var container = L.DomUtil.create('div', 'ovrp-facility-filter leaflet-bar leaflet-control');
            container.innerHTML = '<strong class="ovrp-facility-filter-title">Haltes filteren</strong>' +
                '<label><input type="checkbox" data-filter="wheelchairAccessible"> Rolstoeltoegankelijk</label>' +
                '<label><input type="checkbox" data-filter="bicycleParking"> Fietsparkeren aanwezig</label>';

            L.DomEvent.disableClickPropagation(container);
            L.DomEvent.disableScrollPropagation(container);
            L.DomEvent.on(container, 'change', function(event) {
                var filter = event.target.getAttribute('data-filter');
                if (!filter || !Object.prototype.hasOwnProperty.call(facilityFilters, filter)) {
                    return;
                }

                facilityFilters[filter] = event.target.checked;
                renderStops(loadedStops);
            });

            return container;
        }
    }))();
}

function loadStops(bounds) {
    var requestId = ++stopRequestId;
    var params = new URLSearchParams({
        action: 'ovrp_get_stops',
        north: bounds.getNorth(),
        south: bounds.getSouth(),
        east: bounds.getEast(),
        west: bounds.getWest(),
        zoom: map.getZoom()
    });

    fetch(ajaxUrl + '?' + params.toString())
        .then(function(res) { return res.json(); })
        .then(function(response) {
            if (requestId !== stopRequestId) {
                return;
            }
            if (response.success && Array.isArray(response.data)) {
                if (popupOpen) {
                    pendingStopsRender = response.data;
                } else {
                    renderStops(response.data);
                }
            }
        })
        .catch(function(err) {
            if (requestId === stopRequestId) {
                console.error('Error fetching stops:', err);
            }
        });
}

function loadStopDepartures(stop, popup) {
    if (stop.departures_loaded || stop.departures_loading) {
        return;
    }

    var cacheKey = stop.type + '|' + stop.code;
    var cached = departureCache[cacheKey];
    if (cached && Date.now() - cached.timestamp < 30000) {
        stop.departures = cached.departures;
        stop.departures_loaded = true;
        popup.setContent(createPopupContent(stop));
        return;
    }

    stop.departures_loading = true;
    popup.setContent(createPopupContent(stop));
    var params = new URLSearchParams({
        action: 'ovrp_get_departures',
        stop_type: stop.type,
        stop_code: stop.code
    });

    fetch(ajaxUrl + '?' + params.toString())
        .then(function(res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.json();
        })
        .then(function(response) {
            if (!response.success || !Array.isArray(response.data)) {
                throw new Error('Invalid departure response');
            }
            stop.departures = response.data;
            stop.departures_loaded = true;
            stop.departures_loading = false;
            departureCache[cacheKey] = {
                departures: response.data,
                timestamp: Date.now()
            };
            if (popup._source && popup._source.isPopupOpen()) {
                popup.setContent(createPopupContent(stop));
            }
        })
        .catch(function(err) {
            stop.departures_loading = false;
            stop.departures_error = true;
            console.error('Error fetching stop departures:', err);
            if (popup._source && popup._source.isPopupOpen()) {
                popup.setContent(createPopupContent(stop));
            }
        });
}

function loadRoutes(bounds) {
    var visibleBounds = getBoundsValues(bounds);
    if (boundsContain(routeCoverage, visibleBounds)) {
        if (pendingRouteCoverage && !boundsContain(pendingRouteCoverage, visibleBounds)) {
            routeRequestId++;
            pendingRouteCoverage = null;
            pendingRouteRender = null;
        }
        return;
    }
    if (boundsContain(pendingRouteCoverage, visibleBounds)) {
        return;
    }

    var requestBounds = getPaddedRouteBounds(visibleBounds);
    var requestId = ++routeRequestId;
    pendingRouteCoverage = requestBounds;
    pendingRouteRender = null;
    var params = new URLSearchParams(Object.assign({
        action: 'ovrp_get_routes'
    }, requestBounds));

    fetch(ajaxUrl + '?' + params.toString())
        .then(function(res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.json();
        })
        .then(function(response) {
            if (requestId !== routeRequestId) {
                return;
            }
            if (!response.success || !response.data || !Array.isArray(response.data.routes) ||
                !Array.isArray(response.data.trainDirections) || typeof response.data.trainRouteContext !== 'string') {
                throw new Error('Invalid route response');
            }
            commitRouteRender(response.data.routes, requestBounds, requestId);
            loadTrainRoutes(response.data.trainDirections, requestBounds, requestId, response.data.trainRouteContext);
        })
        .catch(function(err) {
            if (requestId === routeRequestId) {
                pendingRouteCoverage = null;
                console.error('Error fetching route geometry:', err);
            }
        });
}

function getBoundsValues(bounds) {
    return {
        north: bounds.getNorth(),
        south: bounds.getSouth(),
        east: bounds.getEast(),
        west: bounds.getWest()
    };
}

function getPaddedRouteBounds(bounds) {
    var paddingRatio = 0.15;
    var latitudePadding = (bounds.north - bounds.south) * paddingRatio;
    var longitudePadding = (bounds.east - bounds.west) * paddingRatio;
    return {
        north: Math.min(90, bounds.north + latitudePadding),
        south: Math.max(-90, bounds.south - latitudePadding),
        east: Math.min(180, bounds.east + longitudePadding),
        west: Math.max(-180, bounds.west - longitudePadding)
    };
}

function boundsContain(outer, inner) {
    return !!outer && outer.north >= inner.north && outer.south <= inner.south &&
        outer.east >= inner.east && outer.west <= inner.west;
}

function commitRouteRender(routes, coverage, requestId) {
    if (requestId !== routeRequestId) {
        return;
    }
    if (popupOpen) {
        pendingRouteRender = {
            routes: routes,
            coverage: coverage,
            requestId: requestId,
            append: false
        };
        return;
    }

    if (!boundsContain(coverage, getBoundsValues(map.getBounds()))) {
        pendingRouteCoverage = null;
        loadRoutes(map.getBounds());
        return;
    }

    renderRoutes(routes);
    routeCoverage = coverage;
}

function appendTrainRouteRender(routes, coverage, requestId) {
    if (requestId !== routeRequestId) {
        return;
    }
    if (popupOpen) {
        queueRouteRender(routes, coverage, requestId, true);
        return;
    }
    renderRoutes(routes, true);
}

function queueRouteRender(routes, coverage, requestId, append) {
    if (pendingRouteRender && pendingRouteRender.requestId === requestId) {
        pendingRouteRender.routes = pendingRouteRender.routes.concat(routes);
        pendingRouteRender.append = pendingRouteRender.append && append;
        return;
    }
    pendingRouteRender = {
        routes: routes,
        coverage: coverage,
        requestId: requestId,
        append: append
    };
}

function flushPendingMapRenders() {
    if (popupOpen) {
        return;
    }
    if (pendingStopsRender) {
        var stops = pendingStopsRender;
        pendingStopsRender = null;
        renderStops(stops);
    }
    if (!pendingRouteRender) {
        return;
    }

    var pending = pendingRouteRender;
    pendingRouteRender = null;
    if (pending.requestId !== routeRequestId) {
        return;
    }
    if (!boundsContain(pending.coverage, getBoundsValues(map.getBounds()))) {
        pendingRouteCoverage = null;
        loadRoutes(map.getBounds());
        return;
    }

    renderRoutes(pending.routes, pending.append);
    routeCoverage = pending.coverage;
}

function loadTrainRoutes(directions, boundsParams, requestId, routeContext) {
    var nextDirection = 0;
    var concurrency = Math.min(4, directions.length);
    var workers = [];

    directions.slice().sort().forEach(function(direction) {
        getConnectionColor({ transportMode: 'train', ref: direction });
    });

    function fetchNextRoute() {
        if (requestId !== routeRequestId || nextDirection >= directions.length) {
            return Promise.resolve();
        }
        if (popupOpen) {
            return new Promise(function(resolve) {
                map.once('popupclose', function() {
                    setTimeout(function() {
                        fetchNextRoute().then(resolve);
                    }, 0);
                });
            });
        }

        var direction = directions[nextDirection++];
        var cacheKey = routeContext + '|' + direction;
        if (Object.prototype.hasOwnProperty.call(trainRouteCache, cacheKey)) {
            appendTrainRouteRender(trainRouteCache[cacheKey], boundsParams, requestId);
            return Promise.resolve().then(fetchNextRoute);
        }
        var params = new URLSearchParams(Object.assign({
            action: 'ovrp_get_train_route',
            direction_ref: direction
        }, boundsParams));

        return fetch(ajaxUrl + '?' + params.toString())
            .then(function(res) {
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                return res.json();
            })
            .then(function(response) {
                if (requestId !== routeRequestId) {
                    return;
                }
                if (!response.success || !Array.isArray(response.data)) {
                    throw new Error('Invalid train route response for ' + direction);
                }
                cacheTrainRoute(cacheKey, response.data);
                appendTrainRouteRender(response.data, boundsParams, requestId);
            })
            .catch(function(err) {
                if (requestId === routeRequestId) {
                    console.error('Error fetching train route ' + direction + ':', err);
                }
            })
            .then(fetchNextRoute);
    }

    for (var i = 0; i < concurrency; i++) {
        workers.push(fetchNextRoute());
    }
    return Promise.all(workers).then(function() {
        if (requestId === routeRequestId && pendingRouteCoverage === boundsParams) {
            pendingRouteCoverage = null;
        }
    });
}

function cacheTrainRoute(key, routes) {
    var existingIndex = trainRouteCacheOrder.indexOf(key);
    if (existingIndex !== -1) {
        trainRouteCacheOrder.splice(existingIndex, 1);
    }
    trainRouteCache[key] = routes;
    trainRouteCacheOrder.push(key);
    while (trainRouteCacheOrder.length > trainRouteCacheLimit) {
        delete trainRouteCache[trainRouteCacheOrder.shift()];
    }
}

function renderRoutes(routes, append) {
    if (!append) {
        routeLayer.clearLayers();
        routeFeatureLayers = [];
    }

    routes.forEach(function(route) {
        var connections = Array.isArray(route.connections) ? route.connections : [];
        var paths = Array.isArray(route.coordinates) ? route.coordinates : [];
        if (!connections.length) {
            return;
        }

        var connection = connections[0];
        var color = getConnectionColor(connection);
        paths.forEach(function(path) {
            if (!Array.isArray(path) || path.length < 2) {
                return;
            }
            var line = L.polyline(path, {
                color: color,
                weight: 5,
                opacity: 0.82,
                smoothFactor: 2,
                renderer: routeRenderer,
                bubblingMouseEvents: false
            });
            line.on('click', function(event) {
                openRoutePopup(event.latlng, connections);
            });
            routeLayer.addLayer(line);
            routeFeatureLayers.push({ layer: line, connections: connections });
        });
    });
}

function getConnectionColor(connection) {
    var mode = connection.transportMode || 'bus';
    var key = mode + '|' + (connection.ref || connection.name || '');
    if (mode !== 'train' && isHexColor(connection.colour)) {
        return connection.colour.charAt(0) === '#' ? connection.colour : '#' + connection.colour;
    }
    if (connectionColors[key]) {
        return connectionColors[key];
    }

    var colorIndex = nextColorIndexes[mode] || 0;
    nextColorIndexes[mode] = colorIndex + 1;
    var hue = (colorIndex * 137.508) % 360;
    connectionColors[key] = 'hsl(' + hue.toFixed(1) + ', 84%, 39%)';
    return connectionColors[key];
}

function isHexColor(value) {
    return typeof value === 'string' && /^#?(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(value.trim());
}

function openRoutePopup(latlng, clickedConnections) {
    var connectionsByKey = {};
    clickedConnections.forEach(function(connection) {
        var key = getRoutePopupConnectionKey(connection);
        if (!Object.prototype.hasOwnProperty.call(connectionsByKey, key)) {
            connectionsByKey[key] = connection;
        }
    });
    routeFeatureLayers.forEach(function(feature) {
        if (distanceToPolylinePixels(feature.layer, latlng) > 10) {
            return;
        }
        feature.connections.forEach(function(connection) {
            var key = getRoutePopupConnectionKey(connection);
            if (!Object.prototype.hasOwnProperty.call(connectionsByKey, key)) {
                connectionsByKey[key] = connection;
            }
        });
    });
    var connections = Object.keys(connectionsByKey).map(function(key) {
        return connectionsByKey[key];
    }).sort(function(a, b) {
        return (a.name || '').localeCompare(b.name || '', undefined, { numeric: true, sensitivity: 'base' });
    });
    function renderConnection(connection) {
        var mode = connection.transportMode || 'bus';
        var color = getConnectionColor(connection);
        var url = connection.scheduleUrl || '';
        if (!url && mode !== 'train') {
            var isBoat = mode === 'water';
            var baseUrl = isBoat
                ? (config.boatScheduleUrl || (scheduleBaseUrl + 'veerdienstregeling/'))
                : (config.lineScheduleUrl || (scheduleBaseUrl + 'dienstregeling/'));
            var separator = baseUrl.indexOf('?') !== -1 ? '&' : '?';
            var prefix = isBoat ? 'ovbo' : 'ovld';
            url = baseUrl + separator + prefix + '_direction=' + encodeURIComponent(connection.direction || 'outbound') +
                '&' + prefix + '_line=' + encodeURIComponent(connection.ref || '') +
                '&' + prefix + '_variant=' + encodeURIComponent(getServiceDate());
        }
        if (!url) {
            return '';
        }

        var name = escapeHtml(connection.name || '');
        var textColor = mode !== 'train' && isHexColor(connection.textColour)
            ? (connection.textColour.charAt(0) === '#' ? connection.textColour : '#' + connection.textColour)
            : '#fff';
        var badge = '<span style="display:inline-block;margin:3px 5px 3px 0;padding:4px 9px;border-radius:999px;font-size:12px;font-weight:700;background-color:' +
            escapeHtml(color) + ';color:' + escapeHtml(textColor) + ';text-align:center;">' + name + '</span>';
        return '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener noreferrer" data-analytics-event="map_line_click" data-analytics-stop="" data-analytics-line-or-connection="' +
            escapeAttribute(connection.name || '') + '" data-analytics-service-ref="' + escapeAttribute(connection.ref || '') +
            '" data-analytics-direction="' + escapeAttribute(connection.direction || '') +
            '" data-analytics-transport-mode="' + escapeAttribute(mode) + '" style="text-decoration:none;">' + badge + '</a>';
    }

    var lines = connections.filter(function(connection) {
        return connection.transportMode !== 'train';
    });
    var trains = connections.filter(function(connection) {
        return connection.transportMode === 'train';
    });
    var sections = [];
    if (lines.length) {
        sections.push('<strong style="color:#861121;font-size:14px;display:block;margin-bottom:6px;">Lijnen op deze locatie:</strong>' +
            '<div>' + lines.map(renderConnection).filter(Boolean).join('') + '</div>');
    }
    if (trains.length) {
        sections.push('<strong style="color:#861121;font-size:14px;display:block;margin:8px 0 6px;">Treinen op deze locatie:</strong>' +
            '<div>' + trains.map(renderConnection).filter(Boolean).join('') + '</div>');
    }
    var choices = sections.join('');

    if (!choices) {
        return;
    }
    var content = '<div style="font-size:14px;min-width:220px;font-family:\'circularstd-bold\',sans-serif;">' +
        choices + '</div>';
    if (!activeRoutePopup) {
        activeRoutePopup = L.popup({ maxWidth: 360 });
    }
    activeRoutePopup.setLatLng(latlng).setContent(content);
    if (map.hasLayer(activeRoutePopup)) {
        activeRoutePopup.update();
    } else {
        activeRoutePopup.openOn(map);
    }
}

function getRoutePopupConnectionKey(connection) {
    var mode = connection.transportMode || 'bus';
    return mode === 'train'
        ? getTrainConnectionKey(connection)
        : [mode, connection.ref || connection.name || ''].join('|');
}

function getTrainConnectionKey(connection) {
    var endpoints = [
        String(connection.departure || '').trim().toLowerCase(),
        String(connection.destination || '').trim().toLowerCase()
    ].filter(Boolean);
    var service = String(connection.lineCode || connection.trainType || connection.badge || '').trim().toLowerCase();
    if (endpoints.length === 2 && service) {
        endpoints.sort();
        return ['train', service, endpoints[0], endpoints[1]].join('|');
    }
    return ['train', connection.ref || connection.name || ''].join('|');
}

function distanceToPolylinePixels(line, latlng) {
    var points = line.getLatLngs().map(function(point) {
        return map.latLngToLayerPoint(point);
    });
    var target = map.latLngToLayerPoint(latlng);
    var minimum = Infinity;
    for (var i = 1; i < points.length; i++) {
        var start = points[i - 1];
        var end = points[i];
        var dx = end.x - start.x;
        var dy = end.y - start.y;
        var lengthSquared = dx * dx + dy * dy;
        var ratio = lengthSquared === 0
            ? 0
            : Math.max(0, Math.min(1, ((target.x - start.x) * dx + (target.y - start.y) * dy) / lengthSquared));
        var nearestX = start.x + ratio * dx;
        var nearestY = start.y + ratio * dy;
        var distanceX = target.x - nearestX;
        var distanceY = target.y - nearestY;
        minimum = Math.min(minimum, Math.sqrt(distanceX * distanceX + distanceY * distanceY));
    }
    return minimum;
}

function renderStops(stops) {
    loadedStops = stops;
    var currentZoom = map.getZoom();
    var newMarkerStore = {};
    var toAdd = [];
    var hiddenLines = window.ovrepMapConfig.hiddenLines || [];
    var hiddenBoatLines = window.ovrepMapConfig.hiddenBoatLines || [];

    stops.forEach(function(stop) {
        if (facilityFilters.wheelchairAccessible && stop.wheelchair_accessible !== true) {
            return;
        }
        if (facilityFilters.bicycleParking && stop.has_bicycle_parking !== true) {
            return;
        }

        var hasVisibleLine = false;
        if (stop.lines && stop.lines.length > 0) {
            for (var i = 0; i < stop.lines.length; i++) {
                var line = stop.lines[i];
                var lineRef = line.lineRef;
                if (line.transportMode === 'water' || stop.type === 'boat') {
                    if (hiddenBoatLines.indexOf(lineRef) === -1) {
                        hasVisibleLine = true;
                        break;
                    }
                } else {
                    if (hiddenLines.indexOf(lineRef) === -1) {
                        hasVisibleLine = true;
                        break;
                    }
                }
            }
        }

        if (!hasVisibleLine) {
            return;
        }

        var key = stop.type + '_' + stop.code;
        if (markerStore[key]) {
            markerStore[key].bindPopup(createPopupContent(stop));
            markerStore[key].ovrpStop = stop;
            newMarkerStore[key] = markerStore[key];
            delete markerStore[key];
        } else {
            var marker = (currentZoom >= 13 && stop.type !== 'train') ? createDetailedMarker(stop) : createSimpleMarker(stop);
            if (marker) {
                marker.ovrpStop = stop;
                newMarkerStore[key] = marker;
                toAdd.push(marker);
            }
        }
    });

    Object.keys(markerStore).forEach(function(key) {
        clusters.removeLayer(markerStore[key]);
    });

    if (toAdd.length > 0) {
        clusters.addLayers(toAdd);
    }

    markerStore = newMarkerStore;
}

function createSimpleMarker(stop) {
    var symbol = stop.type === 'train' ? '🚂' : (stop.type === 'boat' ? '⛴️' : '🚌');
    var color = '#861121';

    var icon = L.divIcon({
        html: '<div style="width:32px;height:32px;background-color:' + color + ';border-radius:50%;display:flex;align-items:center;justify-content:center;color:white;font-size:18px;border:2px solid white;box-shadow:0 4px 8px rgba(0,0,0,0.3);">' +
            symbol + '</div>',
        iconSize: [32, 32],
        className: 'ovrp-marker-icon',
    });
    var marker = L.marker([stop.lat, stop.lon], { icon: icon });
    marker.bindPopup(createPopupContent(stop));
    return marker;
}

function createDetailedMarker(stop) {
    var color = '#861121';

    var marker = L.circleMarker([stop.lat, stop.lon], {
        radius: 7,
        fillColor: color,
        color: '#fff',
        weight: 2,
        opacity: 1,
        fillOpacity: 0.9,
    });
    marker.bindPopup(createPopupContent(stop));
    
    var displayName = stop.name || '';
    marker.bindTooltip(displayName, {
        permanent: false,
        direction: 'top',
        offset: [0, -15],
    });
    return marker;
}

function createPopupContent(stop) {
    var platformVal = '';
    
    if (stop.platform) {
        platformVal = stop.platform.toString().trim();
    }

    var platformHtml = '';
    if (platformVal) {
        platformHtml = '<div style="color:#707070 !important; font-size:12px !important; margin-top:2px !important; margin-bottom:8px !important; font-family:\'Helvetica Neue\',Helvetica,Arial,sans-serif !important; font-weight:500 !important; display:block !important;">' + escapeHtml(platformVal) + '</div>';
    }

    var facilityIcons = [
        { key: 'has_shelter', label: 'Abri aanwezig', path: '<path d="M3 11.5 12 5l9 6.5M5.5 10.5V20h13v-9.5M9 20v-5h6v5"/>' },
        { key: 'has_bicycle_parking', label: 'Fietsparkeren aanwezig', path: '<circle cx="6" cy="17" r="3"/><circle cx="18" cy="17" r="3"/><path d="m6 17 4-8 4 8H6Zm4-8h4m-1 0 5 8m-5-8-2 4"/>' },
        { key: 'has_toilet', label: 'Toilet aanwezig', path: '<circle cx="8" cy="5" r="2"/><circle cx="16" cy="5" r="2"/><path d="M6 10h4l-1 4 2 6m5-10h2l2 8h-4l-1-5-2 7"/>' }
    ];
    var facilityIconsHtml = facilityIcons.filter(function(facility) {
        return stop[facility.key] === true || stop[facility.key] === 1 || stop[facility.key] === '1';
    }).map(function(facility) {
        return '<span class="ovrp-facility-icon" role="img" aria-label="' + escapeHtml(facility.label) + '" title="' + escapeHtml(facility.label) + '">' +
            '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + facility.path + '</svg></span>';
    }).join('');

    var wheelchairHtml = '<div class="ovrp-wheelchair-status">' +
        '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="4" r="2"/><path d="M11 8h4l1 5h4M9 8l-2 7a6 6 0 1 0 10 5M12 10l-2 5h5"/></svg>' +
        '<span>Rolstoeltoegankelijk: <strong>' + (stop.wheelchair_accessible ? 'Ja' : 'Nee') + '</strong></span></div>';
    var facilitiesHtml = '<div class="ovrp-facilities">' + wheelchairHtml + facilityIconsHtml + '</div>';

    var lineMap = {};
    
    (stop.lines || []).forEach(function(line) {
        var nameStr = (line.name || '').trim();
        if (nameStr) {
            lineMap[nameStr] = {
                name: nameStr,
                colour: line.colour,
                textColour: line.textColour,
                lineRef: line.lineRef || nameStr,
                direction: line.direction || 'outbound',
                transportMode: line.transportMode || 'bus'
            };
        }
    });

    (stop.departures || []).forEach(function(dep) {
        var nameStr = (dep.line || '').trim();
        if (nameStr && !lineMap[nameStr]) {
            lineMap[nameStr] = {
                name: nameStr,
                colour: '#861121', 
                textColour: '#ffffff',
                lineRef: dep.lineRef || nameStr,
                direction: dep.direction || 'outbound',
                transportMode: dep.transport_mode || 'bus'
            };
        }
    });

    var sortedLines = Object.keys(lineMap).map(function(key) {
        return lineMap[key];
    }).sort(function(a, b) {
        return (a.name || '').localeCompare(b.name || '', undefined, { numeric: true, sensitivity: 'base' });
    });

    var serviceDate = getServiceDate();

    var lineBadges = sortedLines.length > 0
        ? sortedLines.map(function(line) {
            var label = escapeHtml(line.name || '');
            
            var bg = (line.colour || '').trim();
            if (bg === '') {
                bg = '#861121';
            } else if (bg.indexOf('#') !== 0) {
                bg = '#' + bg;
            }

            var fg = (line.textColour || '').trim();
            if (fg === '') {
                fg = '#ffffff';
            } else if (fg.indexOf('#') !== 0) {
                fg = '#' + fg;
            }

            var ref = line.lineRef || line.name || '';
            var direction = line.direction || 'outbound';
            var lineBaseUrl = (line.transportMode === 'water' || stop.type === 'boat')
                ? (config.boatScheduleUrl || (scheduleBaseUrl + 'veerdienstregeling/'))
                : (config.lineScheduleUrl || (scheduleBaseUrl + 'dienstregeling/'));
            var sep = lineBaseUrl.indexOf('?') !== -1 ? '&' : '?';
            var url = (line.transportMode === 'water' || stop.type === 'boat')
                ? lineBaseUrl + sep + 'ovbo_direction=' + encodeURIComponent(direction) + '&ovbo_line=' + encodeURIComponent(ref) + '&ovbo_variant=' + serviceDate
                : lineBaseUrl + sep + 'ovld_direction=' + encodeURIComponent(direction) + '&ovld_line=' + encodeURIComponent(ref) + '&ovld_variant=' + serviceDate;

            var finalFg = fg;
            if (fg === '#ffffff' || fg === '#fff') {
                if (bg.length === 7) {
                    var c = bg.substring(1);
                    var r = parseInt(c.substring(0, 2), 16) || 0;
                    var g = parseInt(c.substring(2, 4), 16) || 0;
                    var b = parseInt(c.substring(4, 6), 16) || 0;
                    var brightness = (r * 299 + g * 587 + b * 114) / 1000;
                    if (brightness > 150) {
                        finalFg = '#000000';
                    }
                }
            }

            return '<a href="' + escapeHtml(url) + '" target="_blank" data-analytics-event="map_line_click" data-analytics-stop="' + escapeAttribute(stop.name) + '" data-analytics-line-or-connection="' + escapeAttribute(line.name || '') + '" data-analytics-service-ref="' + escapeAttribute(ref) + '" data-analytics-direction="' + escapeAttribute(direction) + '" data-analytics-transport-mode="' + escapeAttribute(line.transportMode || stop.type || '') + '" style="text-decoration:none;">' +
                '<span style="display:inline-block;margin:0 4px 4px 0;padding:3px 8px;border-radius:999px;font-size:11px;font-weight:700;background-color:' + escapeHtml(bg) + ';color:' + escapeHtml(finalFg) + ';min-width:28px;text-align:center;">' + label + '</span></a>';
        }).join('')
        : '';

    var linesHtml = (stop.type !== 'train' && stop.type !== 'boat' && lineBadges)
        ? '<div style="margin-top:8px;font-size:12px;line-height:1.4;"><strong>Lijnen:</strong><div style="margin-top:4px;">' + lineBadges + '</div></div>'
        : '';

    var departuresHtml = '';
    function formatDepartureTime(dep) {
        var time = escapeHtml(dep.time || '');
        if (dep.is_cancelled) {
            return '<span style="color:#d00;text-decoration:line-through;">' + time + '</span> <span style="color:#d00;font-weight:700;">(vervallen)</span>';
        }
        var delay = Number(dep.delay_seconds || 0);
        if (delay === 0) {
            return dep.expected_time ? escapeHtml(dep.expected_time) : time;
        }
        var minutes = Math.ceil(Math.abs(delay) / 60);
        var sign = delay > 0 ? '+' : '-';
        var color = delay > 0 ? '#d00' : '#0a0';
        return time + ' <span style="color:' + color + ';">' + sign + minutes + '</span>';
    }

    if (stop.departures && stop.departures.length > 0) {
        var depItems = stop.departures.map(function(dep) {
            var lineLabel = escapeHtml(dep.line || '');
            var lineType = dep.lineRef && config.lineTypes ? config.lineTypes[dep.lineRef] : '';
            var destLabel = escapeHtml(dep.destination || '');
            var timeLabel = formatDepartureTime(dep);
            var departureLine = null;
            (stop.lines || []).some(function(line) {
                if (line.lineRef && line.lineRef === dep.lineRef) {
                    departureLine = line;
                    return true;
                }
                return false;
            });
            var bg = (departureLine && departureLine.colour ? departureLine.colour : '').trim();
            if (bg === '') {
                bg = '#861121';
            } else if (bg.indexOf('#') !== 0) {
                bg = '#' + bg;
            }
            var fg = (departureLine && departureLine.textColour ? departureLine.textColour : '').trim();
            if (fg === '') {
                fg = '#ffffff';
            } else if (fg.indexOf('#') !== 0) {
                fg = '#' + fg;
            }
            var finalFg = fg;
            if (fg.toLowerCase() === '#ffffff' || fg.toLowerCase() === '#fff') {
                if (bg.length === 7) {
                    var c = bg.substring(1);
                    var r = parseInt(c.substring(0, 2), 16) || 0;
                    var g = parseInt(c.substring(2, 4), 16) || 0;
                    var b = parseInt(c.substring(4, 6), 16) || 0;
                    var brightness = (r * 299 + g * 587 + b * 114) / 1000;
                    if (brightness > 150) {
                        finalFg = '#000000';
                    }
                }
            }
            var lineBadge = '<span style="display:inline-block;margin:0 4px 0 0;padding:3px 8px;border-radius:999px;font-size:11px;font-weight:700;background-color:' + escapeHtml(bg) + ';color:' + escapeHtml(finalFg) + ';min-width:28px;text-align:center;">' +
                lineLabel + (lineType ? ' ' + escapeHtml(lineType) : '') + '</span>';
            var extraLabel = dep.is_extra_train
                ? ' <span style="color:#003082;font-weight:700;">(extra trein ' + escapeHtml(dep.train_number || '') + ')</span>'
                : (dep.is_realtime_added_stop ? ' <span style="color:#003082;font-weight:700;">(extra stop)</span>' : '');
            var url = '';

            if (stop.type === 'bus' && dep.lineRef && dep.transport_mode !== 'water') {
                var direction = dep.direction || 'outbound';
                var busBaseUrl = config.lineScheduleUrl || (scheduleBaseUrl + 'dienstregeling/');
                var sepBus = busBaseUrl.indexOf('?') !== -1 ? '&' : '?';
                url = busBaseUrl + sepBus + 'ovld_direction=' + encodeURIComponent(direction) + '&ovld_line=' + encodeURIComponent(dep.lineRef) + '&ovld_variant=' + serviceDate;
            } else if (stop.type === 'boat' || dep.transport_mode === 'water') {
                var direction = dep.direction || 'outbound';
                var boatBaseUrl = config.boatScheduleUrl || (scheduleBaseUrl + 'veerdienstregeling/');
                var sepBoat = boatBaseUrl.indexOf('?') !== -1 ? '&' : '?';
                url = boatBaseUrl + sepBoat + 'ovbo_direction=' + encodeURIComponent(direction) + '&ovbo_line=' + encodeURIComponent(dep.lineRef) + '&ovbo_variant=' + serviceDate;
            } else if (stop.type === 'train' && dep.schedule_url) {
                url = dep.schedule_url;
            }

            if (url) {
                var tripNumber = dep.journey_number || dep.train_number || '';
                return '<div style="margin-top:2px;"><a href="' + escapeHtml(url) + '" target="_blank" data-analytics-event="map_departure_click" data-analytics-stop="' + escapeAttribute(stop.name) + '" data-analytics-line-or-connection="' + escapeAttribute(dep.line || '') + '" data-analytics-service-ref="' + escapeAttribute(dep.lineRef || '') + '" data-analytics-destination="' + escapeAttribute(dep.destination || '') + '" data-analytics-direction="' + escapeAttribute(dep.direction || '') + '" data-analytics-transport-mode="' + escapeAttribute(dep.transport_mode || stop.type || '') + '" data-analytics-trip-number="' + escapeAttribute(tripNumber) + '" data-analytics-departure-time="' + escapeAttribute(dep.time || '') + '" style="color:inherit;text-decoration:none;font-size:12px;line-height:1.4;">' + lineBadge + '→ ' + destLabel + ' <span style="font-weight:bold;">' + timeLabel + '</span>' + extraLabel + '</a></div>';
            }
            return '<div style="margin-top:2px;font-size:12px;line-height:1.4;">' + lineBadge + '→ ' + destLabel + ' <span style="font-weight:bold;">' + timeLabel + '</span>' + extraLabel + '</div>';
        }).join('');

        if (depItems) {
            departuresHtml = '<div style="margin-top:12px;font-size:12px;line-height:1.4;"><strong>Volgende geplande ritten:</strong><div style="margin-top:4px;">' + depItems + '</div></div>';
        }
    } else if (stop.departures_loading) {
        departuresHtml = '<div style="margin-top:12px;font-size:12px;line-height:1.4;">Vertrektijden laden…</div>';
    } else if (stop.departures_error) {
        departuresHtml = '<div style="margin-top:12px;font-size:12px;line-height:1.4;">Vertrektijden konden niet worden geladen.</div>';
    } else if (stop.departures_loaded) {
        departuresHtml = '<div style="margin-top:12px;font-size:12px;line-height:1.4;">Geen vertrekken gevonden in de komende twee uur.</div>';
    }

    var departuresUrlHtml = '';
    if (stop.departures_url) {
        departuresUrlHtml = '<div style="margin-top:12px;"><a href="' + escapeHtml(stop.departures_url) + '" target="_blank" data-analytics-event="actual_departures_click" data-analytics-stop="' + escapeAttribute(stop.name) + '" style="color:#861121;text-decoration:underline;font-weight:bold;font-size:12px;font-family:\'circularstd-bold\', sans-serif;">Actuele vertrektijden</a></div>';
    }

    return '<div style="font-size:14px;min-width:220px;font-family:\'circularstd-bold\', sans-serif;">' +
            '<strong style="color:#861121;font-size:14px;font-family:\'circularstd-bold\', sans-serif;display:block;margin-bottom:2px;">' + escapeHtml(stop.name) + '</strong>' +
            platformHtml +
            facilitiesHtml +
            linesHtml +
            departuresHtml +
            departuresUrlHtml +
            '</div>';
}

function escapeHtml(text) {
    if (typeof text !== 'string') return '';
    var div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function escapeAttribute(text) {
    return escapeHtml(String(text || '')).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

document.addEventListener('click', function(event) {
    var target = event.target && event.target.closest ? event.target : null;
    var link = target ? target.closest('[data-analytics-event]') : null;
    if (!link) {
        return;
    }

    var eventName = link.dataset.analyticsEvent;
    var params = {
        transit_product: 'ovalino_map',
        stop_name: link.dataset.analyticsStop || ''
    };

    if (eventName === 'map_line_click' || eventName === 'map_departure_click') {
        params.line_or_connection = link.dataset.analyticsLineOrConnection || '';
        params.service_ref = link.dataset.analyticsServiceRef || '';
        params.direction = link.dataset.analyticsDirection || '';
        params.transport_mode = link.dataset.analyticsTransportMode || '';
    }
    if (eventName === 'map_departure_click') {
        params.destination = link.dataset.analyticsDestination || '';
        params.trip_number = link.dataset.analyticsTripNumber || '';
        params.departure_time = link.dataset.analyticsDepartureTime || '';
        params.service_date = getServiceDate();
    }

    if (typeof window.gtag === 'function') {
        window.gtag('event', eventName, params);
        return;
    }

    var dataLayer = window.dataLayer = window.dataLayer || [];
    var eventData = { event: eventName };
    Object.keys(params).forEach(function(key) {
        eventData[key] = params[key];
    });
    dataLayer.push(eventData);
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMap);
} else {
    initMap();
}

window.ovrepMap = {
    getMap: function() { return map; },
    loadStops: loadStops,
    loadRoutes: loadRoutes,
    refresh: function() {
        if (!map) {
            return false;
        }
        map.invalidateSize();
        loadStops(map.getBounds());
        loadRoutes(map.getBounds());
        return true;
    }
};

})();