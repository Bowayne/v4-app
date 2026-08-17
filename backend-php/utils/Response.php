<?php
// Response Utility - Format all API responses consistently

class Response {
    public static function success($data = null, $message = 'Success', $statusCode = 200) {
        http_response_code($statusCode);
        return json_encode([
            'success' => true,
            'message' => $message,
            'data' => $data
        ]);
    }

    public static function error($message = 'Error', $statusCode = 400, $errors = null) {
        http_response_code($statusCode);
        return json_encode([
            'success' => false,
            'message' => $message,
            'errors' => $errors
        ]);
    }

    public static function paginated($items, $total, $page, $perPage, $message = 'Success') {
        http_response_code(200);
        return json_encode([
            'success' => true,
            'message' => $message,
            'data' => $items,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => ceil($total / $perPage)
            ]
        ]);
    }
}
?>
